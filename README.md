<div id="top"></div>

<div align="center">
  <a href="https://codeberg.org/bridgeeighteen/b18-retro">
    <img src="https://assets.bridge18.qzz.io/logo_text.svg" alt="十八桥社区" height="60">
  </a>

<h3 align="center">WAP 门户</h3>

  <p align="center">
    十八桥社区公共服务的 WAP 门户，与大部分老旧设备兼容。
    <br />
    <br />
    <a href="https://codeberg.org/bridgeeighteen/b18-retro/issues">反馈 Bug</a>
    ·
    <a href="https://codeberg.org/bridgeeighteen/b18-retro/issues">请求新功能</a>
    <br />
    <br />
    <img src="https://img.shields.io/gitea/pull-requests/all/bridgeeighteen/b18-retro?gitea_url=https%3A%2F%2Fcodeberg.org" alt="PR 总数">
    <img src="https://img.shields.io/github/stars/bridgeeighteen/b18-retro.svg" alt="GitHub Stars 总数">
    <img src="https://img.shields.io/gitea/stars/bridgeeighteen/b18-retro?gitea_url=https%3A%2F%2Fcodeberg.org" alt="Codeberg Stars 总数">
    <img src="https://img.shields.io/gitea/issues/all/bridgeeighteen/b18-retro?gitea_url=https%3A%2F%2Fcodeberg.org" alt="Issues 总数">
    <img src="https://img.shields.io/packagist/v/bridgeeighteen/b18-retro" alt="Composer 版本">
    <img src="https://img.shields.io/packagist/l/bridgeeighteen/b18-retro" alt="许可证">
  </p>
</div>

## 关于本项目

这是十八桥社区为老旧设备特别准备的 WAP 门户，接入基于 [Flarum](https://flarum.org/) 的[社区论坛](https://bridge18.qzz.io)和社区[独立开发](https://codeberg.org/bridgeeighteen/b18-exam)的[入站测试系统](https://exam.bridge18.qzz.io)，用以弥补中文互联网旧设备社交服务没有自由方案的遗憾。

## 开始

要获取本地副本并且配置运行，你可以按照下面的示例步骤操作。

### 依赖

- Composer
- PHP >= 8.1，且有 `pdo_sqlite`、`sodium`（含 `libsodium` 库）插件；推荐安装 `curl`（不存在时自动回退到 PHP streams）
- Nginx (OpenResty) / Apache
- 已经部署好的 Flarum 和入站测试系统

### 安装部署
```bash
composer create-project bridgeeighteen/b18-retro
# 如果是非生产环境，也可以克隆仓库，执行：
composer install

cp .env.example .env

# 生成 JWT 密钥、字段加密密钥和 nds/java/s60 通道密钥，按输出填写 .env
composer run-script generate-keys

composer run-script init-db

# 本地运行使用下面的命令启动服务器（部署到服务器不需要，把网站运行目录设置为 /public 就行）：
php -S 127.0.0.1:8080 -t public public/index.php

curl http://127.0.0.1:8080/api/wap/v1/health
```

对于生产环境，要确保 PHP-FPM 运行用户可写 `storage/`（例如 `chown -R www-data:www-data storage`），并设置以下 Cron 任务：

```bash
# 每分钟清理过期 jti、过期测试会话、旧限流窗口与过期论坛缓存
* * * * * composer run-script cleanup >> storage/logs/cleanup.log 2>&1
```

Nginx 参考 `nginx.conf.example`，PHP-FPM 池参考 `php-fpm-pool.conf.example`。`/` 会 302 重定向到 `/wap/`。

### 依赖安全漏洞说明

`composer.json` 对 `firebase/php-jwt` 使用 `^6.10 || ^7.0`。Composer 的审计拦截了一个[弱加密安全漏洞](https://packagist.org/security-advisories/PKSA-y2cr-5h3j-g3ys)（本项目中仅使用 HS256 签名，不涉及该包的加密功能），因此默认安装 7.x；`JWT::encode/decode` 调用方式保持兼容。

---

## 配置

所有配置来自环境变量，`public/index.php` 与 `bin/*.php` 也会读取可选的 `.env`（已存在的进程环境变量优先）。`config/services.php` 不含任何密钥，可安全提交。

| 环境变量 | 说明 | 默认 |
| --- | --- | --- |
| `JWT_SECRET` | JWT HS256 签名密钥，至少 32 字节 | 必填 |
| `JWT_TTL` | JWT 有效期（秒），建议 15–30 分钟 | `1800` |
| `FIELD_KEY` | 32 字节字段加密密钥的 base64 | 必填 |
| `CHANNEL_KEYS` | 客户端平台到 32 字节通道密钥（base64）的 JSON 对象 | 必填（至少一个） |
| `CHANNEL_KEY_NDS` 等 | 单独覆盖某个平台的通道密钥 | — |
| `DB_PATH` | SQLite 文件路径 | `storage/gateway.sqlite` |
| `SESSION_TTL` | 测试会话有效期（秒） | `7200` |
| `EXAM_BASE_URL` | 入站测试系统地址，必须 HTTPS（回环地址可用 HTTP） | 必填 |
| `EXAM_API_KEY` / `EXAM_AUTH_HEADER` / `EXAM_AUTH_SCHEME` | 调用入站测试系统 API 的认证头，默认 `Authorization: Bearer <key>` | 可空 / `Authorization` / `Bearer` |
| `EXAM_TIMEOUT` | 入站测试系统超时（秒） | `10` |
| `FLARUM_BASE_URL` | Flarum 地址，必须 HTTPS（回环可用 HTTP） | 必填 |
| `FLARUM_API_KEY` / `FLARUM_ADMIN_USER_ID` | Flarum 管理员 API Key 与用户 ID | 必填 / `1` |
| `FLARUM_TIMEOUT` | Flarum 超时（秒） | `10` |
| `FLARUM_INVITE_MODE` | `attribute` / `relationship` / `both` / `none` | `attribute` |
| `FLARUM_INVITE_FIELD` | 放在 `data.attributes[...]` 的邀请码字段名 | `fof-doorkey` |
| `FLARUM_RELATIONSHIP_NAME` / `FLARUM_RELATIONSHIP_TYPE` | relationship 注入位置（仅联调校准用） | `doorkey` / `fof-doorkeys` |
| `FLARUM_CACHE_TTL` | 论坛帖子页面/HTML 缓存秒数 | `900` |
| `FLARUM_SESSION_TTL` | WAP 门户论坛登录会话有效期（秒） | `604800` |
| `HANDSHAKE_RATE_LIMIT` | 每 IP 每窗口握手次数 | `60` |
| `EXAM_RATE_LIMIT` | 每 IP/设备每窗口考试 API 次数 | `120` |
| `WAP_RATE_LIMIT` | 每 IP 每窗口 WAP 页面请求数 | `120` |
| `RATE_WINDOW` | 限流窗口（秒） | `60` |

`bin/generate-keys.php` 会打印 `JWT_SECRET`、`FIELD_KEY`、`CHANNEL_KEYS` 三项；通道列表可传参，例如 `php bin/generate-keys.php nds,java`。

---

## 安全模型与关键设计

### 客户端通道 vs 考试通道

系统里有两个不同概念，避免混淆：

- **客户端平台通道**（塞班 `s60` / J2ME `java` / Nintendo DS `nds`）：握手请求中的 `channel`，对应预置通道密钥；JWT 的 `ch` 声明保存的是该平台名。
- **考试通道**（`forum` / `matrix`）：`POST /exam/register` 请求体中的 `channel`，保存在 `exam_session.channel`。

`exam_session.client_channel` 记录登记时的客户端平台通道，用于选择入站测试系统请求的 UA 和 Matrix 凭证加密密钥。

### 握手、JWT 与防重放

1. 客户端用对应平台通道密钥加密随机 `client_nonce`（XChaCha20-Poly1305，格式 `base64(nonce . ciphertext . tag)`），调用 `POST /api/wap/v1/auth/handshake`。
2. 中转层解封并校验 nonce 长度，签发 HS256 JWT：`sub`（匿名设备标识，`dev_` + 32 hex）、`ch`（平台通道）、`sid`（握手时为 `null`，客户端后续用 `session_id` 关联）、`jti`（32 hex）、`iat`、`exp`、`iss`。
3. 每个 JWT 只能用于一次受保护请求。`ReplayGuardMiddleware` 对 `used_jti` 执行 `INSERT OR IGNORE`，`rowCount() === 0` 返回 `409 replay_detected`。因此客户端应在每次请求前握手，或在收到 `replay_detected` 后重新握手。
4. JWT 由中转层用服务端 `JWT_SECRET` 签名并校验；通道密钥不参与 JWT 签名，客户端也不需要验证 JWT 签名。`client_nonce_enc` 用于证明设备持有对应通道密钥。
5. 重新握手会得到新的 `sub`，不会中断已有考试会话。会话访问凭据是“高熵 `session_id` + 匹配的客户端平台通道 `ch`”：同一平台的任意新 JWT 可继续答题；其他通道的 JWT 对该 `session_id` 返回 `404 session_not_found`。`session_id` 由中转层生成，与入站测试系统的 `candidate_id` 完全分离，任何响应都不会出现 `candidate_id`。

### 字段加密与密码

- `FieldCipher` 使用 `sodium_crypto_aead_xchacha20poly1305_ietf`，密文格式 `base64(nonce . ciphertext . tag)`。
- `exam_session.credential` 使用 `FIELD_KEY` 加密保存邀请码 / 注册 Token；Matrix 响应中的 `credential_enc` 则改用该会话 `client_channel` 对应的通道密钥加密，客户端用预置通道密钥解密。
- 论坛登记时，用户密码做 Argon2id 哈希写入 `password_hash`，同时用 `FIELD_KEY` 加密写入 `password_enc`；明文不落库、不转发给入站测试系统。Flarum 注册需要明文密码且随后 `/api/token` 也需要它，因此 `password_enc` 在注册完成（`completed` 或 `pending_email_activation`）后立即清空；若 Flarum 创建用户或换取 Token 暂时失败，会话停在 `passed` / `forum_created`，保留 `password_enc` 供客户端重试本地编排，而不重复调用入站测试系统。
- SQLite 只存 `used_jti`、测试会话、限流计数与解析后的论坛缓存，不存长期用户密码或 Flarum/Matrix 管理凭据。

### 其他

- 所有响应带 `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'`、`Cache-Control: no-store`、`X-Content-Type-Options: nosniff`、`Referrer-Policy: no-referrer`、`X-Frame-Options: DENY`（错误响应也带）。
- 上游 URL 在启动时校验：非回环地址强制 HTTPS。
- 限流基于 SQLite 固定窗口，按 IP 计数，认证后的考试接口额外按 JWT `sub` 计数；不信任 `X-Forwarded-For`。
- 调用入站测试系统 API，统一使用  `b18-retro/<version> (channel=<platform>)` UA。
- Markdown 统一经 `Parsedown::setSafeMode(true)`；不直接透传 Flarum 的 `contentHtml`。

---

## SQLite 结构

见 `database/schema.sql`：

- `used_jti(jti PK, expires_at)` + 过期索引。
- `exam_session`：规范字段之外增加了 `client_channel`、`subject`、`password_enc`、`credential_type`、`passed`、`forum_user_id`、`forum_status`、`updated_at`，用于支持 Matrix 密钥选择、密码暂存、Flarum 激活分支与失败恢复。
- `rate_limit(bucket, window_start, hits)`：固定窗口限流。
- `forum_cache(cache_key, html, expires_at)`：帖子视图缓存（`ForumPostReader` 以 `wap-post:v2:{id}` 为键保存 JSON 视图，单一 TTL 策略）。
- `forum_session(session_key PK, forum_user_id, username, token_enc, created_at, expires_at)`：WAP 门户论坛登录会话；Cookie 只保存随机 `session_key`，Flarum 用户 Token 以 `FIELD_KEY` 加密保存。

`bin/cleanup-jti.php` 清理五张表中的过期行。

---

## API

前缀 `/api/wap/v1`，JSON 请求/响应，统一信封：

```json
{ "ok": true, "data": { } }
{ "ok": false, "data": { "error": { "code": "...", "message": "..." } } }
```

受保护端点接受以下令牌位置（按优先级）：

1. `Authorization: Bearer <token>`
2. `X-B18-Token` 请求头
3. 查询参数 `X-B18-Token`（兼容仅支持在 URL 附加令牌的旧 HTTP 栈；也接受 `token` / `access_token`）

### 端点一览

| 方法 | 路径 | 认证 | 说明 |
| --- | --- | --- | --- |
| GET | `/health` | 否 | 健康检查 |
| POST | `/auth/handshake` | 否 | 通道密钥解封 nonce，签发单次 JWT（按 IP 限流） |
| POST | `/exam/register` | JWT | 登记候选人，返回 `session_id` |
| GET | `/exam/paper` | JWT | 获取试卷，格式可选`json\|text\|bin` |
| POST | `/exam/submit` | JWT | 交卷与论坛 / Matrix 分流 |
| GET | `/exam/status` | JWT | 只读转发入站测试系统候选人状态（已脱敏） |
| GET | `/exam/forum-status` | JWT | 查询论坛用户激活状态 |

### POST `/auth/handshake`

请求：`{"channel":"nds","client_nonce_enc":"<base64>"}`  
响应：`{"token":"<JWT>","expires_in":1800,"server_time":1893452400}`  
错误：`unknown_channel` (422)、`handshake_failed` (400)、`invalid_json` (400)、`rate_limited` (429)。

### POST `/exam/register`

请求：

```json
{
  "channel": "forum",
  "username": "张三",
  "email": "zhangsan@example.com",
  "password": "仅 forum 通道需要",
  "categories": ["IT", "ACGN"]
}
```

- `channel`：`forum` 或 `matrix`。
- `forum` 必须有合法 `email` 和 8–256 字节 `password`；`matrix` 不需要密码。
- 密码不发送给入站测试系统；中转层调用 `POST /api/v1/candidates` 时传 `channel`、`username`、可选 `email`、`categories`。
- 响应只返回 `{"session_id":"exs_...","channel":"forum","status":"registered"}`，不返回 `candidate_id`。

### GET `/exam/paper`

`session_id` 可通过查询参数、`X-B18-Session` 请求头或 JWT `sid` 提供；格式默认 `json`。

格式说明：
- `format=json`：`{session_id, paper_id, questions:[{id, question_html, options}], duration_minutes}`。题干 Markdown 经 Parsedown 转 HTML；选项保持纯文本；`answer` / `correct_answer` / `explanation` 等字段全部丢弃。
- `format=text`：`text/plain; charset=utf-8`，按 `题干\nA. 选项\nB. 选项` 输出，题间空行。
- `format=bin`：`application/octet-stream`，为 Nintendo DS 设计的小端二进制：

```text
uint16 question_count
每条题目：
  uint32 id
  uint16 stem_byte_len   + stem UTF-8（纯文本）
  uint8  option_count
  每个选项：
    uint8  key_byte_len   + key UTF-8（如 "A"）
    uint16 text_byte_len  + text UTF-8
```

上游入站测试系统返回错误时原样映射；已交卷返回 `409 already_submitted`。

### POST `/exam/submit`

请求：

```json
{ "session_id": "exs_...", "paper_id": 5, "answers": { "1": ["A"], "2": ["A", "B"] } }
```

- 答案对象始终以 JSON 对象转发给入站测试系统；`answers` 的单个字符串值会被宽松归一化为单元素数组。
- 本地会先检查会话是否存在、是否过期、`paper_id` 是否与会话一致；不一致直接 `409 stale_paper`，不请求入站测试系统。
- 交卷不自动重试。上游 `409` 的业务码（`time_violation`、`stale_paper`、`no_paper` 等）原样进入响应信封；超时映射为 `504 upstream_timeout`。
- 未通过：`{"passed":false}`，会话标记 `failed`。
- 通过后的分流：
  - **forum**：先把加密凭证落库，再调用 Flarum 创建用户、检查激活、换取 access token。激活时返回 `{passed:true, forum_user_id, login_token}`；需要邮箱激活时返回 `{passed:true, forum_user_id, forum_status:"pending_email_activation", message}`。
  - **matrix**：不调用 Matrix C/S API 和 Synapse、Matrix 验证服务的 API，返回 `{passed:true, credential_type:"matrix_registration_token", credential_enc:"<base64>"}`；`credential_enc` 用该客户端的通道密钥加密。
- **本地编排可恢复**：如果交卷已成功但 Flarum 创建用户或 `/api/token` 失败，会话停留在 `passed` 或 `forum_created`，客户端用新的 JWT 重发同一 `POST /exam/submit` 只会继续 Flarum 步骤，不会再次调用入站测试系统。`completed` / `pending_activation` / `failed` 再提交返回 `409 already_submitted`。

### GET `/exam/status`

转发入站测试系统`GET /api/v1/candidates/{id}?channel=...`，但递归移除 `candidate_id`、`id`、`credential`、`invitation_code`、`registration_token`、`answers`、`password*` 等字段，并附加 `session_id`、`channel`、`local_status`；若上游未提供 `status`/`passed`，回退为本地状态。

### GET `/exam/forum-status`

查询参数/请求头/JWT 提供 `session_id`；仅 `forum` 通道可用。调用 Flarum `GET /api/users/{id}` 检查激活字段（兼容 `isActivated`、`is_activated`、`isEmailConfirmed`、`is_email_confirmed`）：

- 未激活：`{session_id, forum_user_id, forum_status:"pending_email_activation", is_activated:false, message}`
- 已激活：`{session_id, forum_user_id, forum_status:"activated", is_activated:true}`，本地会话同步为 `completed`
- 尚未注册：`409 forum_not_registered`

---

## Flarum 与 FoF Doorman 联调

### 无 CSRF 注册

使用管理员 API Key 时 Flarum 自动跳过 POST/PUT/DELETE 的 CSRF 校验。请求头格式：

```http
Authorization: Token <FLARUM_API_KEY>; userId=<FLARUM_ADMIN_USER_ID>
```

### 邀请码字段

较新版本的 FoF Doorman 邀请码从 `POST /api/users` 的 `data.attributes["fof-doorkey"]` 读取（大小写不敏感）。因此默认配置为：

```env
FLARUM_INVITE_MODE=attribute
FLARUM_INVITE_FIELD=fof-doorkey
```

若实际实例使用旧版 `reflar/doorman` 或定制版本，可按以下方式校准，**只保留验证有效的一种**：

- `attribute`：`data.attributes[FLARUM_INVITE_FIELD]`（可改为 `inviteCode` 等）
- `relationship`：`data.relationships[FLARUM_RELATIONSHIP_NAME].data = {type: FLARUM_RELATIONSHIP_TYPE, id: <邀请码>}`
- `both`：同时发送两处，用于浏览器 DevTools 对照真实注册请求
- `none`：不传邀请码（Flarum 未启用 Doorman 时）

`credential` 为空时不会发送任何邀请码字段。

### 邮箱激活的两条路径

- **无需激活 / Doorman 的 doorkey 设置 `activates: true` / 管理员 API 创建用户绕过激活**：创建后 `GET /api/users/{id}` 返回已激活，或 `/api/token` 成功，直接返回 `login_token`。
- **Require Activation 且邀请码未自动激活**：返回 `pending_email_activation`，不调用 `/api/token`；客户端可轮询 `GET /exam/forum-status`。如果用户对象未暴露激活字段，会尝试 `/api/token`，若返回 401/403 且错误信息包含激活/邮箱确认关键词，则同样识别为待激活。

### Flarum 1.x 兼容

为了保证部分实例向 2.x 迁移之前的使用，当前实现以 Flarum 1.x 与 2.x 共有的 API 为基线，不依赖 2.x 专属端点（如新的 OAuth / Resource API）：

- **令牌与认证**：`POST /api/token` 的 `{token, userId}` 响应、`remember` 参数在 1.x / 2.x 一致；用户操作发送 `Authorization: Token <userToken>`，服务端读取与注册仍使用 `Authorization: Token <apiKey>; userId=<adminUserId>`。
- **用户激活字段**：Flarum 1.x 的 `GET /api/users/{id}` 使用 `isEmailConfirmed`（2.x 常用 `isActivated`），实现同时兼容两种字段及 snake_case 变体；字段缺失时通过 `/api/token` 的 401/403 激活错误判断。
- **帖子正文**：Flarum 1.x 的 `PostSerializer` 只在当前 actor 可编辑帖子时返回原始 `content`；当 `content` 缺失时自动回退到 `contentHtml`，并在服务端按白名单清洗（保留标题、引用、代码块、列表、链接等常见 Markdown 输出标签，移除脚本、事件属性与其它标签）。
- **讨论帖子列表**：优先调用 `GET /api/posts?filter[discussion]=...&sort=number&include=user`；若旧版部署/插件拒绝 `filter[discussion]`（400/404/405），自动回退到 `GET /api/discussions/{id}?include=posts,posts.user`，从 `included` 读取帖子与用户并按 `number` 排序，同时过滤 `contentType !== comment` 的事件帖。
- **发帖与回复**：`POST /api/posts`（回复）与 `POST /api/discussions`（新讨论）的 JSON:API 请求体在 1.x / 2.x 一致；新讨论响应缺少 `firstPost` 关系时回退 `GET /api/discussions/{id}?include=firstPost`。

---

## 门户前端

| 路径 | 说明 |
| --- | --- |
| `/` | 302 到 `/wap/` |
| `/wap/` | 首页与导航（入站测试 / 社区论坛 / 学习资源） |
| `/wap/exam` | 入站测试登记表单 + API 流程说明（纯 HTML 表单，可直接开始测试） |
| `POST /wap/exam/register` | 提交登记信息，创建测试会话并跳转到答题页 |
| `GET /wap/exam/paper` | 答题页（无 JavaScript） |
| `POST /wap/exam/submit` | 提交答案并展示结果页 |
| `GET /wap/exam/status` | 论坛账号邮箱激活状态刷新页 |
| `/wap/forum` | 最新讨论列表；已登录可发起新讨论，未登录显示登录入口 |
| `/wap/forum/posts/{id}` | 讨论阅读页：展示该讨论的帖子列表与回复表单 |
| `GET/POST /wap/forum/login` | 使用 Flarum 用户名/邮箱与密码登录门户论坛会话 |
| `POST /wap/forum/logout` | 退出登录并清除门户会话 |
| `GET/POST /wap/forum/new` | 发起新讨论（需登录） |
| `POST /wap/forum/reply` | 回复讨论（需登录） |
| `/wap/learn` | 自由软件学习资源页，待后续开发 |

### 论坛交互（Flarum 用户 API）

- 登录调用 Flarum `POST /api/token`（`remember: true`）换取用户访问令牌，再读取用户资料；登录成功后写入服务端 `forum_session`，浏览器只拿到 `HttpOnly; SameSite=Lax; Path=/wap` 的随机 Cookie，Flarum Token 不暴露给浏览器。
- 回复调用 `POST /api/posts`，发起新讨论调用 `POST /api/discussions`，均使用当前登录用户的 Flarum Token（`Authorization: Token <userToken>`），不会误用管理员 API Key。读帖、列表仍由服务端使用管理员 Key 读取。
- 所有写操作都是无 JavaScript 的普通表单，带与会话绑定的 HMAC CSRF 令牌；操作失败（未登录、无权限、Flarum 校验错误、网络错误）均渲染纯 HTML 错误/重填页面，并保留已输入内容。
- 讨论页按 Flarum 帖子顺序渲染原文经 Parsedown Safe Mode 后的 HTML；新回复提交后会跳回讨论页并定位到新帖锚点。

---

## 老旧客户端集成要点

- 每个 JWT 单次有效：最稳妥的策略是每次受保护请求前都先 握手；或复用尚未使用的令牌，遇到 `409 replay_detected` 时重新 握手 后重试该请求（交卷除外，见下）。
- 塞班 / Java ME 若 HTTP 栈不支持 `Authorization`，用 `X-B18-Token` 请求头或查询参数。
- J2ME 优先使用 `GET /exam/paper?...&format=text`；NDS 使用 `format=bin` 避免 JSON 解析。
- `POST /exam/submit` 超时后不要自动重试：先调用 `GET /exam/status?session_id=...` 确认是否已交卷，再决定是否重发。即使重发同一交卷请求，本地也不会二次调用入站测试系统；若会话已完成会返回 `409 already_submitted`。
- forum 客户端必须处理 `login_token` 与 `pending_email_activation` 两种成功响应，并可轮询 `/exam/forum-status`。
- NDS / libcurl 建议头：`X-B18-Token: <jwt>`、`Content-Type: application/json`、UA 可自定义；中转层不依赖客户端 UA 识别设备，平台由握手的通道决定。
- Matrix 客户端用 `client_channel` 对应的通道密钥解密 `credential_enc`（同样的 `base64(nonce . ciphertext . tag)` 格式，AAD 为空字符串）。

---

## 本地测试与运维校验

```bash
composer test          # php tests/run.php
php bin/init-db.php
php bin/cleanup-jti.php
php bin/generate-keys.php
```

测试使用内存/临时 SQLite 文件与 `FakeHttpClient`，不访问真实入站测试系统或 Flarum。

## 贡献

贡献让自由软件社区成为了一个非常适合学习、互相激励和创新的地方。你所做出的任何贡献都是**受人尊敬**的。

如果你有好的建议，请复刻（Fork）本仓库并且创建一个拉取请求（Pull Request）。你也可以简单地创建一个议题（Issue），并且添加标签。不要忘记给项目点一个 Star！再次感谢！

1. 复刻（Fork）本项目
2. 创建你的 Feature 分支 (`git checkout -b feature/AmazingFeature`)
3. 提交你的变更 (`git commit -m 'Add some amazing feature'`)
4. 推送到该分支 (`git push origin feature/AmazingFeature`)
5. 创建一个拉取请求（Pull Request）

## 许可证

根据 AGPL-3.0-or-later 许可证分发。AGPL-3.0 的完整副本请见 [LICENSE](LICENSE)。

## 联系我们

Matrix：[#community:millions.bridge18.qzz.io](https://matrix.to/#/#community:millions.bridge18.qzz.io)
