# 服务器与 CDN 缓存协同（0.24.0）

Vela 的 HTML 缓存、WordPress 对象缓存、主机页面缓存和 CDN 是不同层。Vela 不会根据 `Server`、`Via` 或 CDN 响应头自动推断管理凭据，也不会把匿名 HTML 响应改成允许共享缓存。缓存诊断只采集常见 `Age`、`Via`、`Cache-Control`、`CF-Cache-Status`、`X-Cache` 等响应头；中间层也可能不发送这些字段。

## Cloudflare 全区失效

在 **Vela → 性能与缓存 → 服务器 / CDN** 可选启用 Cloudflare 清理。默认关闭。启用前须额外勾选全区影响确认；手动清理也会要求浏览器二次确认。启用后，Vela 已登记的缓存失效事件会延后 20 秒并合并，调用 Cloudflare 固定 API 域名和指定 Zone ID 的 `purge_cache` 接口。没有完整的精确目标清单时执行全区清理，覆盖模板、列表、未知查询和第三方过滤器造成的跨 URL 依赖。

创建 API Token 时只授予目标 Zone 的 **Zone Read** 与 **Cache Purge** 权限。Zone ID 与 Token 可在 Cloudflare 的 Zone 概览 / API Token 页面查看。Token 通过站点 `AUTH_KEY` 派生密钥进行 AES-GCM 加密后保存；更换 WordPress salts 会使既有密文无法解密，需要重新录入 Token。服务器必须启用 OpenSSL；不安全加密不可用时保存会失败。Token 不回显、不写入状态报告，状态只保存操作标签、时间与 HTTP 状态码。

保存后先运行“只读验证 Zone 与 Token”。该请求只确认 Zone Read 权限，不会测试 Cache Purge 权限，也不会清理缓存。再到测试 Zone 手动运行“立即清理 Cloudflare 全区缓存”验证 Purge 权限与影响范围，确认后才启用自动协调。自动清理使用 WordPress 队列（Action Scheduler 可用时优先；否则使用 WP-Cron），并受站点触发队列的运行条件限制；需要稳定及时执行时，应按主机商文档配置系统 Cron 触发 WordPress cron。清理接口返回成功表示 Cloudflare 接受了请求，不代表所有边缘节点已完成更新。

该适配器只负责 Cloudflare CDN。主机页面缓存和其他 WordPress 页面缓存插件须由对应管理界面或适配器单独清理。没有自动清理代理商面板、LiteSpeed / Nginx FastCGI、Varnish 或其他 CDN。自动模式不会从 Vela 自动关闭这些层。停用插件会取消尚未执行的边缘清理任务；卸载时只有明确启用“删除 Vela 数据”才会删除加密令牌与状态。

## 精确 URL / Cache Tag 计划（0.23.0）

Vela 不会从内容依赖或 WordPress 查询自动推断完整 URL / Tag 集合。已审计过某类失效事件的扩展可以使用 `vela_edge_cache_purge_plan` filter 主动提供完整清单；filter 收到默认 `null`、失效原因和原有范围：

```php
add_filter('vela_edge_cache_purge_plan', function ($plan, $reason, $scopes) {
    // 只有确认该事件的所有缓存 URL / Tag 均已覆盖时，才返回精确计划。
    if ($reason === 'my-complete-purge-event') {
        return ['mode' => 'tags', 'items' => ['catalog', 'product-105']];
    }
    return null; // null、无效或不完整计划都会保守使用全区清理。
}, 10, 3);
```

计划必须只选择一种模式：`['mode' => 'files', 'items' => ['https://example.com/path']]` 或 `['mode' => 'tags', 'items' => ['catalog']]`。URL 必须是此前成功只读验证所得 Zone 主机名下的绝对 HTTP(S) 地址；更换 Zone ID 会清除已验证主机名，重新验证前 URL 计划自动回退全区。目标最多 30 个；有凭据、片段、非法项、超过上限、Tag 格式无效、未配置 filter、不同模式被合并或队列中存在旧任务时，整批提升为全区清理，不会静默丢弃某个失效目标。相同类型计划在延迟窗口内去重合并。

这是扩展提供的完整性约定，而不是 Vela 的自动依赖映射。CMS 可见页面、菜单、分页、重定向、语言版本、查询字符串及外部数据都可能产生额外缓存键；无法证明集合完整时返回 `null`，保留全区回退。后台“立即清理”仍然明确使用全区范围。状态只记录清理范围类型，不保存 URL、Tag 或 API 响应正文。

## 扩展接入

### 主机 / 代理提供方接入（0.24.0）

WordPress 没有通用的主机 / 代理 HTML 缓存清理 API。Vela 自动识别 WP Rocket、LiteSpeed Cache、WP Super Cache、W3 Total Cache、WP Fastest Cache 和 Cache Enabler；主机面板、MU 插件、反向代理或其他未识别服务不会被猜测管理方式。扩展可通过 `vela_page_cache_external_providers` 报告当前确实启用的外部 HTML 缓存名称，让 `auto` 接管暂停 Vela 页面缓存和其 Redis 子项：

```php
add_filter('vela_page_cache_external_providers', function ($providers) {
    // 只在自己的主机缓存功能此时确实开启时报告；不要在此做网络请求。
    if (defined('MY_HOST_HTML_CACHE_ENABLED') && MY_HOST_HTML_CACHE_ENABLED) {
        $providers[] = 'My Host HTML Cache';
    }
    return $providers;
});
```

过滤器应快速、无副作用，只返回当前启用的纯文本名称；Vela 会清理格式、去重并限制列表长度。不要从过滤器中调用 `Vela_Features::on('page_cache')` 或再次查询提供方列表，以免递归。此声明只处理缓存所有权，不会发送清理命令。

外部缓存可继续订阅 `vela_page_cache_invalidated`，在自己的安全队列里调用服务商官方清理 API。广域或无法完整映射的事件应全量清理该提供方缓存；只有提供方自身能证明 URL / Tag 完整时才做范围收窄。Vela 不传递登录 Cookie、密钥或任意 URL，也不调用未知的主机 API。实际插件 / 主机组合仍需在测试环境验证启用、让位、内容变更和清理后重新生成。

本地兼容回归使用六个已知页面缓存插件的活动 / 未活动 fixture，并验证站点、网络、MU 和扩展声明对自动所有权的影响；它不等同于安装真实插件的完整版本矩阵。

外部工具可监听既有动作：

```php
add_action('vela_page_cache_invalidated', function ($reason, $scopes = []) {
    // 在此调用你已审计过的服务器缓存 API；自行验证目标、权限、限流与错误处理。
}, 10, 2);

add_action('vela_page_cache_resources_invalidated', function ($resources) {
    // 细粒度 Vela 资源提示；不一定包含可直接转换成 URL 的完整依赖。
}, 10, 1);
```

广域失效会通过 `vela_page_cache_invalidated` 发出；部分按依赖收窄的代码发布可能携带资源列表。内容通知携带内容类型候选范围，不是精确 URL 列表。扩展若无法证明 URL / Tag 映射完整，应按全量失效处理。回调应避免在保存请求内进行慢速网络调用，采用有界队列、去重和安全凭据存储。

在 Vela 响应中出现 `Cache-Control: private`、`no-cache` 或 `no-store` 时，不应配置忽略该策略的共享 HTML 缓存规则。绕过响应会明确发送 `private, no-store`；服务器/CDN 若忽略响应头，必须在缓存规则中排除对应动态路径。发布后通过匿名诊断确认实际的 `CF-Cache-Status` / `Age` / `X-Cache`，并对比 Vela 状态与 HTML 字节。

## 验收边界

本地回归只验证请求构造、输入校验、令牌加密存储、队列去重和状态脱敏，不代替真实 Cloudflare 账号、权限、API 配额、出站网络、边缘传播、主机面板或第三方插件组合验收。首次使用应在测试 Zone 完成连接、手动清理和页面 / 静态资源检查，再考虑启用自动协调。
