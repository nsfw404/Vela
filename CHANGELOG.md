# 更新日志

## 1.0.38 — 2027-01-03

- 按 GSC property 隔离站点地图提交 cooldown；quota / credentials / permission / service / network 错误可停止当前候选批次，写入失败会提示候选可能重复。
- IndexNow 只接受格式正确的 Key 和选中的公开内容类型，排除 attachment / noindex / password / draft；Key 保存失败不误报成功，部分请求已接受但 timestamp 写失败会显示并记录 warning。
- 收录管理页增加 error 状态筛选和手动检查错误摘要；crawler 记录 sitemap index 范围外 locator。
- 空类型选择表示不检查 / 不重提；不对真实 GSC、IndexNow 或测试站外发请求。

## 1.0.37 — 2027-01-02

- Sitemap audit 对未知子表或失败子表保留 `partial`，不会误报完整覆盖；识别其它注册内容类型后只对目标类型作覆盖判断。
- Crawler 在队列含 sitemap / URL 失败时标记 `completed_with_errors` 并显示失败数；CAS 持久化失败时为仍运行的任务重新排程。
- GSC HTTP 429 使用明确 quota error 立即停止本轮；Inspection 失败写入 error / last_checked 以便后续候选公平轮转。SEO 服务 option 写失败会报错，同表单 feature-option 失败会尝试恢复 before-image。
- 未新增真实 GSC / IndexNow 外呼或测试站写入。

## 1.0.36 — 2027-01-02

- 内容类型标题 / 描述模板保留 Vela `{token}`，同时接受常见 Rank Math `%token%`、Yoast `%%token%%` 基础变量别名。
- 未列出的 taxonomy、分页与 custom-field 高级变量不作全兼容承诺；字段、默认回退顺序不变。

## 1.0.35 — 2027-01-02

- SEO 默认值页明确按公开内容类型组织标题 / Meta Description 模板，显示 slug 并说明优先级 / 回退。
- 不改变模板字段、存储、解析或前台输出。

## 1.0.34 — 2027-01-02

- SEO 设置页将搜索服务 / 收录策略与链接 / 附件 URL 分组；补充检查和 IndexNow 提示边界。
- 未改变设置字段、存储、校验、SEO 输出或服务行为。

## 1.0.33 — 2027-01-02

- 重组站点 SEO 默认值页面的信息层级，说明输出开关、首页回退、分享图片和内容类型模板。
- 未改变设置字段、保存 / 校验逻辑、SEO 输出或 provider handoff。

## 1.0.32 — 2027-01-02

- 询盘状态筛选链接位于有明确 label 的 navigation region，方便辅助技术直接跳转到该筛选组。
- 不改变链接目标、查询或样式。

## 1.0.31 — 2027-01-02

- 询盘列表所有列标题增加 `scope="col"`，明确表头与对应数据列的关联。
- 不改变列内容、查询或视觉排版。

## 1.0.30 — 2027-01-02

- 手动录入页根据自动分析是否实际生效，分别显示“提交并分析”或“保存询盘”并解释是否排队。
- 不改变提交校验、分析队列或保存行为。

## 1.0.29 — 2027-01-02

- SEO 实际检查检测到外部 provider 时，明确页面最终响应 tag count 不是单一 provider 的独立输出归属。
- 不改变 tag parsing、SEO 输出或 provider handoff。

## 1.0.28 — 2027-01-02

- 给当前激活的询盘状态筛选链接添加 `aria-current="page"`；非当前视图不标记。
- 筛选功能和视觉样式保持不变。

## 1.0.27 — 2027-01-02

- 询盘列表状态视图新增“已关闭”，可以按现存 `closed` 状态筛选和分页查看。
- 不改变关闭动作、删除流程或数据库记录。

## 1.0.26 — 2027-01-02

- 询盘状态栏新增“分析中”视图，能按现存 `analyzing` 状态筛选正在处理的记录。
- 不修改状态迁移、分析任务或数据库结构。

## 1.0.25 — 2027-01-02

- 询盘清理状态 / 保留天数校验白名单与有限数字；非法值在任何查询 / 删除之前拒绝，并显示未执行反馈。
- 匹配条数表示逐条尝试，不冒称每行已成功删除；回列表提示用户复核。

## 1.0.23 — 2027-01-02

- 从分页 / 筛选询盘列表进入详情、执行人工处理动作后，详情和“返回列表”都保留来源状态筛选和页码。
- filter 使用白名单、页码有界，不改变原操作权限和询盘数据行为。

## 1.0.21 — 2027-01-02

- 询盘列表按当前状态筛选分页，默认每页 50 条并显示过滤后的总条数；页码钳制，筛选切换返回第一页。
- 旧询盘不再仅因固定读取最近 200 条而无法通过列表访问。

## 1.0.20 — 2027-01-02

- 询盘列表增加批量操作结果提示，包含动作名称与选择条数；无选择或无效操作会说明未执行。
- 提示用户核对行状态与日志，不保证 AI / 邮件等外部步骤成功。

## 1.0.19 — 2027-01-02

- 重定向管理新增只读已保存规则模拟，可在保存前确认路径匹配、状态码和目标；不会写规则或向目标发 HTTP 请求。
- 结果明确限制为 Vela 保存规则的单跳模拟，不代表其他 WordPress / plugin / server 规则或后续跳转链。

## 1.0.18 — 2027-01-02

- 缓存诊断可见常见 LiteSpeed、WP Super Cache、FastCGI、CDN / 代理响应头；限制多值数量与字段长度，清理控制字符。
- 说明外部状态头缺失不能证明没有缓存层，Vela 手动失效只清 Vela 自有缓存；拆分缓存资格和诊断报告渲染逻辑。

## 1.0.17 — 2027-01-01

- SEO 编辑页将搜索摘要标明为模拟预览，并为已发布、未加密码内容提供预填实际检查入口；技术检查报告显示检测到的 SEO 所有权状态与实际标签数量。
- 缺失社交标签提示遵守各自子开关；已知 provider 只描述检测状态，不断言具体标签来源；保留只读 HTTP 检查预算与数据边界。

## 1.0.16 — 2026-12-31

- 缓存和重定向的自动接管不再仅凭普通插件的主文件名判定；保留已知 MU 文件的识别。
- Rank Math 重定向仅在模块启用列表有效时触发让位；SEO 状态列出检测到的多个已知提供方。
- 57/57 历史回归、PHP lint 185 文件通过；真实 WordPress 7.2 / PHP 8.3.37 / MySQL 8.4.13 中测试 Yoast、Rank Math、两种邮件插件、两种独立重定向插件与 WP Super Cache 的固定版本启停。
- 安装包 118 文件 / 91 PHP，SHA256 `FADCA3CF83D2FDC1A35117EC2D274B5EFEE5F430DF3053DF4925035C50B431CB`；隔离安装 smoke 13 / antispam 13 / hardening 36 通过。

## 1.0.15 — 2026-12-23

- 修正 WordPress 更新缓存残留旧 Vela `response` 导致成功安装后刷新仍重复提示的问题；清除自身旧响应后按当前安装版本重算。
- 手机端固定保存栏适配安全区与窄屏宽度，后台短页使用连续画布底色；仪表盘采用桌面双栏、手机单栏。
- 保留 WordPress updater、权限、nonce、模板保存和插件业务行为；updater synthetic regression 及真实 WordPress 集成覆盖 stale response 刷新情况。
- 历史回归 57/57、真实 PHP lint 185 文件、真实 WP/MySQL integration、隔离 ZIP 安装（smoke 13 / antispam 13 / hardening 36）通过；ZIP 118 文件 / 91 PHP，SHA256 `B24401B7002FF9D312346312366B5304CCE55F22EB9D45D81CB9B8344C8AD30D`。

## 1.0.14 — 2026-12-22

- 移除 Vela 后台独立「检测更新」菜单、手动检测操作与仪表盘卡片；更新检测、详情和安装统一在 WordPress 插件页完成。
- WordPress 更新详情以结构化方式展示版本、发布日期、最低要求和已转义的 Release 更新说明。
- 包含现有后台界面视觉整理及将仪表盘分组渲染拆分到独立方法；历史回归 57/57、PHP lint 185 文件、插件结构检查 91 个 PHP 文件、真实 WordPress/MySQL 集成及隔离 ZIP 安装通过。
- 安装包 118 文件 / 91 PHP，SHA256 `D7C6CDA954F4F6EF4EF1CB97DA1FC59DD619B7C16FB53BDDB1F8A1C513FB6EC3`。

## 1.0.13 — 2026-12-22（中间包，未发布）

- 更新检测入口与 UI 2.0 改动已验收，但随后为消除审计 blocker 拆分仪表盘 renderer；1.0.13 未作为公开版本发布，由 1.0.14 汇总交付。

## 1.0.12 — 2026-12-22（中间包，未发布）

- 更新检测入口迁移已验收，但随后发现工作区已有后台界面改动；1.0.12 未作为公开版本发布。

## 1.0.11 — 2026-12-22

- 将 Vela 更新检测从「功能开关 → WordPress 功能」中拆出，作为独立「检测更新」页面，并在仪表盘提供入口。
- 使用「检测 Vela 更新」文案；后台界面不显示更新源仓库标识。检测结果仍由 WordPress 原生插件更新页呈现，不会自动安装。
- PHP lint 185 文件、结构检查 91 个插件 PHP 文件、历史 regression 57/57 通过；Docker WordPress 7.2 / PHP 8.3.37 / MySQL 8.4.13 integration 成功，updater synthetic WordPress integration 6 项通过。
- 安装包 118 文件 / 91 PHP，545,551 bytes，SHA256 `36BE0B62E5D4A5EFA6AC5A526883611A3A03169BF453733DF2410F5475FA8A34`；isolated ZIP install + smoke13 + antispam13 + hardening36 passed。公开 Release 已发布，tag CI run `51007037824` 成功，资产 SHA256 已核对一致。
- 完整测试与公开交付状态见本版本发布说明。

## 1.0.10 — 2026-12-22

- 在「功能开关 → WordPress 功能」增加 Vela 官方 GitHub Release 手动检查，更新显示和执行仍由 WordPress 原生插件更新器处理。
- 只接受 `nsfw404/Vela` 的 HTTPS stable `vX.Y.Z` release 和匹配的 ZIP asset；下载后重新校验 Release SHA256，失败即拒绝安装。
- 不启用自动更新；更新按钮使用 capability/nonce，GitHub metadata 请求不跟随重定向、设置响应大小/超时限制并缓存失败以限制请求频率。
- Updater synthetic regression / WordPress integration、完整真实 WP/MySQL 集成、隔离 ZIP 安装和 SHA256 结果见该 tag 的 GitHub Release notes；真实 GitHub 网络更新由 updater CI/config boundary outside local test simulation。

## 1.0.9 — 2026-12-22

- 在「功能开关 → WordPress 功能」增加 Vela 官方 GitHub Release 手动检查，并在 WordPress 原生插件更新页呈现可安装版本。
- 更新源固定为 `nsfw404/Vela` stable Release；只接受预期 HTTPS asset URL 和 SHA256 asset digest，WordPress 下载后本地重新校验，摘要不符时拒绝交给安装器。
- 不开启自动更新；网络失败/响应不合规不会提供包，人工检查支持清除短期失败/版本缓存后重试。
- updater source 固定为 GitHub official API and asset path；安装器前重算 asset SHA256，不符合就拒绝。
- Redis TCP/TLS 连接失败按安全类别提示 DNS、拒绝、超时、网络或 TLS 问题，不显示 transport warning、host 或凭据；缓存仍回退 WordPress。

## 1.0.8 — 2026-12-21

- 将 Turnstile、hCaptcha 和 Google reCAPTCHA 控件插入可识别 Vela 表单的提交按钮上方；没有 submit control 时回退到表单结束前。
- Redis 连接测试继续隐藏服务器原始错误和凭据，但会区分连接、解密、认证、数据库选择、超时及读写响应阶段，失败继续回退 WordPress 缓存。
- 本机历史回归、真实 WordPress/MySQL 集成与 Redis 诊断回归覆盖 widget 定位和安全错误分类；真实 provider challenge 与远程 Redis 仍需现场凭据/服务验证。

## 1.0.7 — 2026-12-21

- 将询盘设置输入处理、凭据预检和保存协调移出后台控制器；控制器仍负责 capability、nonce、错误响应和 redirect。
- AI、搜索、邮件与人机验证凭据加密/迁移失败时保留原设置；新增真实 WordPress/MySQL 失败关闭验证。

## 1.0.6 — 2026-12-21

- 保留批量询盘操作对同一批次统一写入 operation timestamp 的既有行为；增加多行真实 MySQL HTTP 回归断言。
- 不新增用户可见功能、存储字段或数据迁移；详细测试范围见本版本发布记录。

## 1.0.5 — 2026-12-21

- 重构询盘后台单条与批量操作的共享状态转移/删除逻辑，保留现有 action、权限/nonce、状态、队列/邮件/日志副作用和 redirect 合同。
- 增加真实 WordPress/MySQL HTTP 管理操作检查；完整限定本机验收与未覆盖范围见本版本发布记录。

## 1.0.4 — 2026-12-20

- 新增可选 Cloudflare Turnstile、hCaptcha、Google reCAPTCHA v2 Checkbox；默认不选择供应商，原有规则初筛仍可单独使用。
- 为受支持的旧 Vela 表单自动注入 widget，REST/AJAX/admin-post 等路径统一在服务端验证；验证码 Secret Key 加密存储，验证失败或 provider 不可用时拒绝提交。
- 自动化测试只用模拟 provider 响应；没有真实供应商密钥，未宣称在线账号/域名/浏览器挑战已验收。完整报告与限制见私有开发仓库。
- 本机 lint177、历史回归56/56、真实 WP/MySQL 集成（smoke13、产品9、antispam13、hardening36、A-9 15、限流维护33、附件HTTP154、限流HTTP27）通过；隔离 ZIP 安装逐文件匹配并通过 smoke13 + antispam13 + hardening36。
- 安装包 116 文件 / 89 PHP，SHA256 `97B80454D27E4ABE034BBC71F6B548546798588DF0EDF175BB467BDD50DB49DB`。

## 1.0.3 — 2026-12-20

- 新增统一非 AI 询盘初筛，可为识别的 Vela 表单注入 honeypot 与时效凭证；按提交耗时、凭证和低成本内容信号决定是否待复核。
- 疑似询盘原子写入待复核及原因，停止自动 AI、分配和即时通知；保留人工复核路径。该功能不是可靠的人机认证，页面缓存及正常长表单可能带来误判。
- 本机真实 WP/MySQL 初筛 10 项、smoke13、产品9、hardening36、A-9 15、限流维护33、附件HTTP154、限流HTTP27、历史回归56/56、PHP lint177 通过；完整前台浏览器询盘闭环和真实持久对象缓存后端未验。
- 安装包 116 文件 / 89 PHP，SHA256 `D6D244228C322A8E4D825B37B22B80B747071E11339B6C7B841ACE97A6561D2E`。隔离 ZIP 安装逐文件匹配并通过 13 smoke + 36 hardening。

## 1.0.2 — 2026-12-20

- 产品详情页询盘由服务端绑定已发布产品；普通联系表单可选产品，既有显式产品 ID 表单保持兼容。
- 询盘保存产品关联并在后台显示产品标题；同邮箱不同产品/需求可分别处理，完整内容精确相同的重试按窗口去重。
- 本机真实 WordPress/MySQL 专项 9 项、附件 HTTP154、限流 HTTP27、smoke13、hardening36、A-9 15、限流维护33、历史回归55/55、PHP lint174 项已通过。完整前台浏览器闭环与持久对象缓存后端未测试。
- 安装包 115 文件 / 88 PHP，SHA256 `EF37B981CF192CFBCF10C76512CDCFE67ED50224A0FC4719B3AAC811E71A8C2E`，与源码逐文件核验通过；v1.0.2 Release 下载 ZIP 534,880 字节，SHA256 独立核对一致，tag CI run `50633567002` 成功。


## 1.0.1 — 2026-12-18

- 修复 OpenAI 兼容服务的根地址调用：模型发现与聊天请求自动补齐 `/v1`，已有 `/v1` 时不重复添加。
- 使用合成询盘完成一次真实模型发现、分析成功与无效模型失败路径；未发送邮件，未配置外部搜索。完整供应商矩阵仍未覆盖。
- 1.0.0 标签与安装包保持冻结；此版本只包含兼容性修复和对应公开说明。

## 1.0.0 — 2026-12-18

- 自用生产版正式包：完成真实 WordPress/MySQL 权限合同、D9 hardening 36 项、A-9 历史删除定向场景与 D12 全新隔离自动快速开始 60 项真实 HTTP。
- 完成 `.20 → 1.0.0-rc1 → 文件删除重装 → .20 → 1.0.0-rc1 → 1.0.0` 六阶段升级，内容、字段、菜单、主题和代码数据保持；正式包与 rc1 仅版本字段不同。
- 正式 ZIP 115 文件 / 88 PHP，SHA256 `2DFCC7697218B518603286B5020AFBC55D058DF534046507862312302B11BC5E`，已通过隔离安装逐字节核对、13 smoke + 36 hardening。
- 内容恢复仍为 Beta；持久对象缓存、多站点、外部服务和完整供应商矩阵不属于本版本承诺。

## 0.30.42 — 2026-12-18

- 后续验收（不改插件/ZIP）：本机真实三资源预览/回滚91项、旧版往返恢复63项、缓存20场景128项、主线三轮含浏览器128项、Yoast SEO29.1隔离共存通过；完整1.0门槛仍未闭环，保持预发布。逐轮截图/URL、合成导出、环境和开发证据仅存私有开发档案。

- T3 匿名询盘原子限流：非 autoload options 的新 IP key 为 `vela_inquiry_rate_v1_ip_` + `sha256(canonicalIP)`；JSON schema 1 保存 count 与 Unix expiry；`GET_LOCK` 最多等待 2 秒、`CONNECTION_ID()` fence，锁/连接/DB/容量/未知异常 503 fail closed；`rate_window>=60` 秒、`rate_limit>=1` 次。
- canonical IP 只解析一次；缺失/非法地址 400，超限 429；附件、询盘、日志、分配和队列前拒绝，拒绝无副作用。
- 正常获准按当前 window 续期，允许静默清零/重置；拒绝不续期，重复/附件/DB 失败不退款；cap 4096、cleanup 100 挂 `vela_cleanup`，DB version 4。
- 旧 workers 需排空，旧大窗口不承诺无损迁移；外部对象缓存的真实行为未测试。
- 本机 PHP 8.3.37 / WordPress 7.2 / MySQL 8.4.13：32 个同 IP 并发请求精确 5 成功 / 27 限流；维护33、附件HTTP154、限流HTTP27、smoke13、hardening32、历史回归54/54通过。外部持久对象缓存仍未测试。
- 双仓库交付、main/tag CI 和 v0.30.42 预发布完成；重新下载 533,636 字节 ZIP 与本机包逐字节一致，SHA256 `9757D2885152664E7C30DC943B746A6187660F241595C7E57391DBF36968BF38`，83 字节 SHA256SUMS 匹配。

## 0.30.41 — 2026-12-18

- 新询盘附件直接保存到 WordPress 根目录外的私有目录；支持 `VELA_INQUIRY_PRIVATE_DIR`，要求 PHP 可写且 Web 不可直读。
- 管理员/编辑者下载需 VIEW 权限及绑定询盘/附件的 nonce；响应强制附件下载、`nosniff` 和私有无缓存。
- 扩展名配置与固定格式集合共同约束上传，检查实际 MIME/结构；多文件、入库失败清理及旧 uploads 附件受控迁移保留补偿路径。邮件、删除与保留期清理兼容旧/私有附件。
- 本机环境备份/恢复可选包含受 manifest 和路径检查保护的私有附件归档。格式检查不是病毒扫描，不承诺所有嵌入对象或 polyglot 检测。
- 最终真实 loopback HTTP 154/154 通过（保留中间 127-check 失败记录）；真实 PHP lint 164 文件、历史桩/SQLite 54/54、真实 WP/MySQL 13+32、结构 87 PHP、CSS 225 classes、最终私有/公开 diff 审计零 blocker（91.679/A、92.225/A）已记录。包为 114 文件 / 87 PHP，严格 SHA 清单 17/17；独立 ZIP 安装 114/114 文件 SHA 匹配、13+32 检查通过。main/tag CI 与 v0.30.41 预发布完成，独立下载 530,163 字节 ZIP SHA256 `8B7D53C4A84CF469A6D7AB93DA8C3DB17AB9109DA2F626FBAEBF1F9A462704A0`，SHA256SUMS 匹配。DOC/XLS 二进制正向仍未覆盖；T2 按限定范围交付，其他生产版门槛继续待办。
- 0.30.39/0.30.40 凭据修复随本版本集成交付，下面保留各自变更说明；没有另建对应标签或 Release。

## 0.30.40 — 2026-12-18

- 修复邮件设置中明确清除凭据被旧 `plain:` 迁移提前失败阻断的问题；清除所选服务商密钥和 OAuth 令牌不再依赖 OpenSSL，未选中的服务商资料保持不变。
- 替换所选服务商凭据时先应用新输入，再迁移其他旧凭据；加密失败仍保持失败关闭。

## 0.30.39 — 2026-12-17

- 当 OpenSSL / 安全随机数不可用或加密过程失败时，拒绝保存新凭据，不再写入 `plain:` 明文降级值。
- 邮件、OAuth、AI、搜索、Google Search Console、Redis 与 Cloudflare 凭据在加密失败时不更新选项；询盘设置先完成所有新凭据加密，再写入配置。
- 旧 `plain:` 凭据仍可读取以供服务连续性；保存设置时先迁移为 AES-256-GCM `v1:` 密文，迁移失败保留原选项并返回安全错误。管理员也可重新录入或明确清除。
- 修复解密合法字符串 `0` 被 PHP falsy 处理误判为空的问题。

测试结果与未覆盖项见私有开发报告 `docs/reports/2026-12-17-credential-encryption/REPORT.md`。

## 0.30.38 — 2026-12-17

- 首次迁移到独立公开插件仓库；完整开发工程与历史由私有开发仓库保存。
- 当前页面编辑器与 SEO 使用独立 CSS / JavaScript 资源；页面恢复通过 AJAX 回填草稿。
- 包含页面代码导出、发布状态面板、统一预览入口和询盘表单前台接入。
- 本次迁移保留既有 0.30.38 安装 ZIP 的字节和 SHA256，不修改冻结安装包。
- 已执行 PHP 8.3.37 语法检查，以及真实 WordPress 7.2 / MySQL 的激活、草稿、发布、并发拒绝和内容导出集成冒烟。
- 仍待完整验收：统一预览全部边界、模板/联合发布回滚、缓存矩阵、跨版本升级及外部服务联调。内容恢复保持 Beta。

安装包 SHA256：`97B86C9307157E75A6220B8CE67DC193F3E98D893257E7DA81522054879804BC`。

更早版本在开发档案中保留，不把历史局部验收结果等同于当前版本完整通过。
