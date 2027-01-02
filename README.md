# Vela

**Vela · 轻装建站，自在远航。** HTML-first 的 WordPress 轻量建站插件。
开发者维护原生 HTML / CSS / JavaScript，WordPress 提供内容、用户权限、媒体和路由，Vela 负责模板、草稿预览、代码发布、SEO、缓存和询盘。

当前源码版本：**1.0.29**。WordPress **6.0+**，PHP **8.0+**；可安装版本与验收范围以对应 Release 为准。

1.0.29 在 SEO 实际检查报告检测到外部 SEO provider / Vela 让位时，说明标签数量来自最终响应，不能据此归因到单一 provider；不会改变计数或输出。

1.0.28 给选中的询盘状态视图添加 `aria-current="page"`，让当前筛选状态能传达给辅助技术；未改变查询或视觉样式。

1.0.27 补上“已关闭”询盘状态筛选 tab，使已有状态 badge / cleanup and list query 能从 UI 直接访问。

1.0.21 为询盘列表增加按当前状态筛选的分页，默认每页 50 条，让较早记录也可访问；页码和总数由受限服务器端查询生成。

1.0.20 在询盘批量操作后说明所选动作与所选条数；空选/无效动作显示未执行，提示用户核对行状态和日志，不把已提交操作冒称外部邮件或 AI 服务成功。

1.0.19 在重定向管理页增加只读 GET 路径模拟，显示是否命中已保存规则、状态码和目标；不保存/启用规则、不发 HTTP 请求，也不模拟其他插件、WordPress Canonical 或服务器端跳转。

1.0.18 的匿名缓存诊断扩展记录 LiteSpeed、WP Super Cache、FastCGI 等常见响应状态头；只展示清洗后的有限原始值，不把缺少响应头误解为“没有外层缓存”，也不把 Vela 手动失效冒称为 CDN / 主机清理。

1.0.17 将 SEO 编辑预览明确标为“非实际输出”，已发布且未受密码保护的内容可直接打开预填的实际检查；实际响应报告显示所有权检测状态和 Title、Description、Canonical、robots、社交标签、JSON-LD 数量。缺少社交标签提示遵循 Vela 的总开关与 Open Graph / Twitter 子开关，不猜测具体标签由哪个插件生成。

1.0.16 修正缓存与重定向的插件同名误报，只在 Rank Math 重定向模块有效启用时让位，并在检测到多个已知 SEO 插件时列出它们。自动让位不代表第三方服务已配置或全部组合已验证。

1.0.15 修复成功更新后 WordPress 更新缓存仍保留旧 Vela response、刷新再次提示的问题；同时收紧手机保存栏边缘、统一后台短页底色并将桌面仪表盘调整为双栏。1.0.14 移除 Vela 后台独立「检测更新」入口，更新检测、详情和安装统一在 WordPress 插件页完成；更新详情展示结构化版本信息、要求及已转义的 Release 更新说明，同时改进后台页面视觉样式并抽离仪表盘内容区域。1.0.11 曾在 Vela 后台提供独立手动检测入口。1.0.10 增加官方 Release 更新与 SHA256 校验；1.0.9 细分 Redis 安全连接诊断；1.0.8 将 Turnstile、hCaptcha、reCAPTCHA v2 Checkbox 控件移动到可识别 Vela 表单的提交按钮上方；1.0.7 抽离询盘设置保存协调逻辑，保留凭据失败关闭；1.0.6 补齐询盘批量操作共享时间戳合同；1.0.5 整理询盘后台单条与批量状态操作的内部实现，保留现有权限、nonce、状态与响应行为；1.0.4 增加三种可选的人机验证；1.0.3 增加统一非 AI 询盘初筛。历史版本 Release 保持冻结，历史 0.30.x 记录不表示当前版本仍处于该版本线。

## 安装

1. 从 [GitHub Releases](https://github.com/nsfw404/Vela/releases) 下载 `vela-<版本>.zip`，并核对随附 `SHA256SUMS.txt`。
2. 在 WordPress「插件 → 安装插件 → 上传插件」上传 ZIP，安装并启用。
3. 在 Vela 后台安装并启用配套 **Vela Theme**，再维护页面与模板。
4. 页面代码采用「保存草稿 → 登录预览 → 明确发布」。保存草稿不会直接修改正式代码；WordPress 页面状态独立保存。

GitHub 自动生成的 Source code 压缩包用于阅读源码。直接安装请使用 Release 附带、顶层目录为 `vela/` 的安装 ZIP。

## 功能

- 页面 HTML / CSS / JavaScript、站点模板、自定义内容类型与字段。
- 代码草稿、受限预览、正式发布、发布历史与备份。
- SEO 元数据、结构化数据、重定向及诊断。
- 可选页面缓存与依赖失效；Redis/CDN 集成需要单独配置和验证。Redis 连接诊断按安全阶段分类但不披露凭据。
- 询盘表单及可选 AI、邮件集成；外部服务需要独立账号与密钥。
- 内置非 AI 询盘初筛：识别的 Vela 表单带隐藏检测字段和时效凭证，疑似记录保留待复核，不自动分析、分配或即时通知；这不是可靠的人机验证，可能误判，需人工复核。
- 可选 Turnstile、hCaptcha 或 reCAPTCHA v2 Checkbox；已识别 Vela 表单的控件显示在提交按钮上方，REST/AJAX/admin-post 等服务端统一核验。需自行申请服务商密钥；验证失败或服务不可用时拒绝提交。

询盘附件默认保存到 `dirname(ABSPATH)/vela-private-inquiries`，也可通过 `VELA_INQUIRY_PRIVATE_DIR` 指定私有且 PHP 可写的目录。实现拒绝相对路径、symlink 根目录及 `ABSPATH` / 已知 `DOCUMENT_ROOT` 内位置；WordPress 在 Web 子目录时默认位置可能仍被拒绝，需配置 Web 根目录外目录。管理员和编辑者通过具有 nonce 的授权端点下载。升级前同时备份数据库及私有附件，旧 uploads 附件需完成受控迁移后才能撤去其旧公开副本。

上传格式取配置允许列表与内置 PDF/DOC/XLS/JPEG/PNG/WebP/DOCX/XLSX/ZIP/CSV/TXT 集合的交集，并检查实际 MIME 和格式结构。需要 Fileinfo；ZIP/OOXML 需要 ZipArchive，OOXML 还需要 DOMDocument，缺失时对应格式拒绝。内容检查不等于病毒扫描，也不保证排除所有图像尾部载荷或归档内嵌对象。

## 当前边界

当前补丁源码为 1.0.11。内容恢复仍为 Beta；持久对象缓存、第三方插件及外部 AI/邮件/CDN 集成范围以对应版本发布记录为准，不把模拟响应或有限本机组合表述为完整生产矩阵。
2026-12-18 补充本机合成验收：D9 hardening36项、A-9 历史删除15项、D12 快速开始真实 HTTP60项、正式安装13+36项，以及`.20→rc1→文件删除重装→.20→rc1→1.0.0`六阶段升级75项通过。正式包 SHA256 为 `2DFCC7697218B518603286B5020AFBC55D058DF534046507862312302B11BC5E`；6组匿名页面截图/DOM/包SHA证据留存私有开发档案。浏览器截图与 DOM 几何已记录，未做人工图像视觉判读。内容恢复 Beta、持久对象缓存和外部服务矩阵继续延期。
0.30.41 附件真实 HTTP 154/154、恢复、隔离 ZIP 安装及公开 CI/Release 下载核验已通过；530,163 字节 ZIP SHA256 为 `8B7D53C4A84CF469A6D7AB93DA8C3DB17AB9109DA2F626FBAEBF1F9A462704A0`。DOC/XLS 二进制正向样本仍未覆盖，内容检查不等于完整恶意文件检测。0.30.39/0.30.40 凭据修复随 0.30.41 集成，没有另建对应标签或 Release。
0.30.42 T3 使用非 autoload options：新 IP key 为 `vela_inquiry_rate_v1_ip_` + `sha256(canonicalIP)`，JSON schema 1 保存 count/Unix expiry；每站/IP `GET_LOCK` 最多等待 2 秒，使用 `CONNECTION_ID()` SQL fence，`rate_window>=60` 秒、`rate_limit>=1` 次。canonical IP 单次解析，400/429/503 fail-closed 分层；正常获准续期，拒绝不续期，重复/附件/DB 失败不退款；cap 4096、cleanup 100、DB version 4。32 个并发 HTTP 请求验得精确 5 成功/27 限流；真实 MySQL 锁竞争、故障和拒绝副作用检查通过。外部持久对象缓存未测试；旧 workers 需排空，旧大窗口不保证无损迁移。公开版本和安装包以 GitHub Release 实际状态为准。
公开 [v0.30.42 预发布](https://github.com/nsfw404/Vela/releases/tag/v0.30.42) 的 533,636 字节 ZIP 已独立下载逐字节匹配，SHA256 `9757D2885152664E7C30DC943B746A6187660F241595C7E57391DBF36968BF38`；83 字节 SHA256SUMS 匹配。main CI `50132590849`、tag CI `50133337171` 的 PHP 8.0/8.2/8.3 语法及发布流程通过，不代表其他运行时组合已实测。
原始 HTML/JavaScript 仅交给受信任的代码作者。启用 AI、背景核实、邮件或敏感附件接收前，应核对凭据保存、请求目标及数据外发边界；当前存在已记录、尚待修复的条件性安全风险，不应直接视为相关集成已经通过安全验收。

本仓库只发布插件源码和公开交付资料；需求、测试、环境及完整开发历史保存在独立开发仓库。源码位于 `vela/`，安装包从同一源码构建。`.release-seed/` 仅保留首次迁移的冻结 0.30.38 安装包，确保首个标签无需网络依赖也能核对原始字节；正常下载请使用 GitHub Releases。

## 发布与许可证

每个版本使用 `v<版本>` 标签、对应更新日志、安装 ZIP 和 SHA256。发布工作流先检查语法与版本，再创建 GitHub Release；已交付版本不覆写。

本项目按 **GPL-2.0-or-later** 发布，许可证正文见 `LICENSE`。
