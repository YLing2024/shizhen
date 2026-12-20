# 拾帧 API

所有接口都挂在站点根下。除媒体文件与 HTML 页面外，响应均为 JSON：
`Content-Type: application/json; charset=utf-8`，成功包 `{"ok":true,...}`，失败包 `{"ok":false,"error":"…"}`（可能附带少量机器可读字段）。
所有示例使用占位域名 `https://img.example.com`、占位身份 `X-Auth-User: <user>` 与 `X-Shizhen-Origin: <token>`，不要在真实部署中复用示例密钥。

## 认证模式

应用支持两种认证模式，由 `auth_mode` 配置（环境变量 `SHIZHEN_AUTH_MODE` 覆盖）：`oidc`（默认，直连标准 OIDC 登录）与 `gateway`（旧反向代理头认证，只用头、无本地会话）。生产直连使用 `oidc`；旧网关在 DNS 切换前仍可兼容访问。

### 本地会话（oidc 模式）

- `GET /login` 发起标准 OIDC Authorization Code + PKCE(S256) 流程，`state` / `nonce` / `code_verifier` 保存在独立 PHP 会话 Cookie（`sz_oidc`，HttpOnly、SameSite=Lax、Path=/，HTTPS 或配置强制时 Secure）。
- `GET /oidc/callback` 严格校验 state、用授权码和 `code_verifier` 换取 token，并验证 `id_token`：ES256 签名（公钥来自 `/jwks.json`，缓存到 `data/oidc-jwks.json`，过期或未知 kid 时重取）、`iss`、`aud`（含 `azp` 约束）、`exp`（60 秒时钟偏差）、`nonce` 与可选 `allowed_subjects`。失败返回 401 简单错误页并写固定服务端日志（不回显 token/堆栈）。
- 成功后生成 32 字节随机令牌，仅把 SHA-256 哈希写入 SQLite `sessions` 表（登录时清理过期行），Set-Cookie `sz_session`（名称可配）：`HttpOnly`、`SameSite=Lax`、`Path=/`、默认 7 天过期；HTTPS 自动 `Secure`（`session_cookie_secure` 可覆盖测试/特殊代理）。
- `GET /logout` 删除本地会话行、清除 Cookie 并 `302` 到 `/login`；不调用认证中心的全局 `end_session`，保持单站退出语义。

### 网关头兼容（gateway / 双模式）

| 头 | 来源 | 必需性 |
|---|---|---|
| `X-Auth-User` | 前置网关/代理注入（单个用户名，≤128 字节，无控制字符） | 所有 `/api/items`、`/api/admin/*` 与受保护页面需要身份时必需 |
| `X-Shizhen-Origin` | 前置代理按共享密钥注入 | 配置了 `origin_token` 时必需 |

- `oidc` 模式判定顺序：优先本地会话 Cookie；会话无效时尝试网关兼容头。`gateway` 模式只接受网关头，不读取或创建本地会话。
- 网关头只有在 `origin_token` 非空且 `X-Shizhen-Origin` 合法（`hash_equals` 比较）时才可信；`origin_token` 为空时裸 `X-Auth-User` 一律忽略（API 401、页面 302）。`origin_token` 配置优先级：`SHIZHEN_ORIGIN_TOKEN` > `lib/config.local.php` > 空字符串。
- 失败语义：
  - JSON API（`/api/*`）：缺少合法会话/网关头，或仅有被忽略的裸 `X-Auth-User` → `401 {"ok":false,"error":"authentication required"}`；已配置 `origin_token`、带了 `X-Auth-User` 但 `X-Shizhen-Origin` 缺失或不匹配 → `403 {"ok":false,"error":"invalid gateway token"}`。
  - 受保护页面（`/`、`/upload`、`/admin`）：未登录 → `302` 到 `/login?next=<URL 编码的原相对路径>`；`next` 只接受站内相对路径（拒绝绝对 URL、`//host`、反斜杠、控制字符与编码绕过，非法值回退 `/`）。
- **公开路由**：`/i/`、`/t/` 与静态资源（`/assets/*`、`/favicon.ico` 跳转）；公开媒体路由不读取也不要求会话或身份头。

所有写接口（`POST`）额外校验 `Origin` 与请求 `Host` 同源（同时兼容默认 80/443 端口）：

- `Origin: null`、跨域或格式错误 → `403 {"ok":false,"error":"cross-origin request rejected"}`；
- 缺少 `Origin`（curl、同源表单/导航）允许通过；
- 直连或反代必须保留原始 `Host` 头，否则同源校验会失败（见 README 部署示例）。

## 错误码

| HTTP | 含义（典型 `error`） | 常见位置 |
|---|---|---|
| 400 | 参数缺失/非法（`name and size are required`、`bad upload reference`、`chunk missing`、`chunk length mismatch`、`invalid limit`） | 所有 JSON 接口 |
| 401 | 未登录、会话过期/不存在或仅有不可信裸 `X-Auth-User`（`authentication required`）；OIDC 回调验证失败返回简单错误页 | `/api/items`、`/api/admin/*`、页面与 `/oidc/callback` |
| 403 | 网关令牌缺失/不匹配（`invalid gateway token`）、跨域 POST（`cross-origin request rejected`）；gateway 模式回调/登录不可用 | `/api/items`、管理接口 |
| 404 | 资源不存在（`not found`、`upload session not found`）或未知 `/api/*`（`not found`） | 所有接口、媒体路由 |
| 405 | 方法不允许，带 `Allow` 头（`method not allowed`） | 所有 JSON 接口 |
| 409 | 分片乱序（`expected_index`、`received`）或文件未传完（`received`、`expected`） | chunk / finish |
| 413 | 单文件超过 `SZ_MAX_UPLOAD`、单片超过 PHP 限制或图片像素积超过 `SZ_MAX_PIXELS` | init / chunk / finish |
| 415 | 扩展名不支持、内容伪装成媒体、真实 MIME 与扩展名/种类不符（`文件内容与扩展名不符，或不是受支持的媒体格式`） | init / finish |
| 429 | 同时进行的上传会话达到 16 个（`同时进行的上传太多了，请稍后重试`） | init |
| 500 | 服务端错误（`internal error`、`保存作品失败`、`服务器无法创建临时文件` 等）；详细原因只写服务端日志 | 任意 |
| 507 | 配额不足，`error` 里带剩余容量说明 | init |

`405` 的 `Allow` 头为允许的方法（如 `Allow: GET`、`Allow: POST`）。服务端未知异常统一返回 500，不返回堆栈、SQL 或文件路径。

---

## 管理接口（需要登录）

以下请求需要本地会话 Cookie（例如 `-b 'sz_session=<token>'`），或在配置了 `origin_token` 时使用 `-H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>'` 兼容访问。所有写接口按上述规则校验 `Origin`。

### `GET /api/items`

鉴权：本地会话 Cookie，或网关 `X-Auth-User` + 配置时的 `X-Shizhen-Origin`。按 `created_at DESC, id DESC` 返回管理页列表。

查询参数：

| 名称 | 位置 | 类型 | 默认 | 约束 |
|---|---|---|---|---|
| `limit` | query | int | 48 | 1–200（数字 1–4 位；`0` 或非数字 → 400；>200 会被钳制到 200） |
| `offset` | query | int | 0 | ≥0（数字 1–10 位；负数或非数字 → 400） |

成功 `200`：

```json
{
  "ok": true,
  "items": [
    {
      "id": "f9jmHtZK3f",
      "kind": "image",
      "ext": "png",
      "mime": "image/png",
      "name": "demo.png",
      "title": "",
      "size": 68,
      "width": 1,
      "height": 1,
      "duration": 0,
      "url": "/i/f9jmHtZK3f.png",
      "thumb": "/t/f9jmHtZK3f",
      "created_at": 1797741376
    }
  ],
  "total": 1,
  "limit": 48,
  "offset": 0,
  "has_more": false
}
```

字段约定：

- `id`：10 位随机公开 ID（`[A-Za-z0-9]`，无元音字母表，避免拼出单词），由 `random_int()` 生成，不可预测。
- `kind`：`image` | `video`。
- `ext`：落盘规范扩展名（`jpg`/`png`/`gif`/`webp`/`mp4`/`webm`/`mov`）。
- `mime`：由文件内容嗅探得到的规范 MIME。
- `name`：清洗后的显示文件名（保留原始扩展名大小写之外的信息）；`title`：可选标题。
- `url`：根相对地址 `/i/<id>.<ext>`。
- `thumb`：缩略图/封面地址 `/t/<id>`；图片没有缩略图（例如 GIF）时回退为原图 URL；视频无封面时为 `null`。
- `size`：原始文件字节数；`width`/`height`：像素，未知为 0。
- `duration`：视频秒数，未知或图片为 0。
- `created_at`：Unix 时间戳（秒，UTC epoch），前端按浏览器本地时区显示。

curl：

```bash
curl -s 'https://img.example.com/api/items?limit=20&offset=0' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>'
```

副作用：无。失败：`400`（分页参数非法）、`401/403`（鉴权失败）。

### `GET /api/admin/stats`

鉴权：本地会话 Cookie，或网关 `X-Auth-User` + 配置时的 `X-Shizhen-Origin`。
参数：无。

成功 `200`：

```json
{
  "ok": true,
  "stats": {
    "count": 3,
    "images": 2,
    "videos": 1,
    "used": 1048576,
    "quota": 996147200,
    "remaining": 995098624
  }
}
```

- `used` = `items.size` 总和（原文件字节）+ 当前 `data/thumbs` 与 `data/posters` 目录大小；不包含 SQLite、日志与进行中上传的临时分片。
- `quota` 默认 950 MiB（`SHIZHEN_QUOTA` 可覆盖）；`remaining = max(0, quota - used)`。
- 进行中上传的配额占用在 `init` 准入时以 `used + SUM(uploads.size) + 本次 size` 计算，避免并发超卖。

curl：

```bash
curl -s 'https://img.example.com/api/admin/stats' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>'
```

副作用：无。失败：`401/403`。

### `POST /api/admin/upload/init`

鉴权：本地会话 Cookie 或网关身份头 + `Origin`（若浏览器发送）。
开始一个上传会话，请求体 JSON（读取上限 2 MiB）：

| 字段 | 位置 | 类型 | 必填 | 默认 | 校验 / 说明 |
|---|---|---|---|---|---|
| `name` | body | string | 是 | — | 原始文件名；去路径/控制字符/双向控制符/尖括号，截断至 180 字符并保留扩展名；空名 → 400 |
| `size` | body | int | 是 | — | 声明字节数；必须 >0（空文件 → 400）且 ≤ `SZ_MAX_UPLOAD`（默认 300 MiB，超限 → 413） |
| `type` | body | string | 否 | `''` | 浏览器 MIME，仅作参考，不作为信任依据 |

允许扩展名：`jpg/jpeg/png/gif/webp` → `image`，`mp4/webm/mov` → `video`；`jpeg` 规范化为 `jpg`；其他 → 415。

配额与并发（同一 `BEGIN IMMEDIATE` 事务内执行，防止并发 init 超卖）：

1. 清理超过 `SZ_TMP_TTL`（默认 86400 秒）的旧上传会话（删除 `uploads` 行与临时 `.part` 文件）。
2. 若 `used + 进行中上传声明大小总和 + 本次 size > quota` → `507`，`error` 带剩余容量。
3. 若进行中会话数 ≥ 16 → `429`。
4. 创建 `data/tmp/<upload_id>.part` 与 `uploads` 行；`upload_id` 为 24 位十六进制（12 字节 CSPRNG），同时检查 `data/` 目录与 `.htaccess`。

成功 `200`：

```json
{
  "ok": true,
  "upload_id": "e966d639367245cc7951fe6d",
  "chunk_size": 4194304,
  "upload": {"name": "demo.png", "size": 12345, "kind": "image"}
}
```

- `chunk_size` 默认 4 MiB（可由 `SHIZHEN_CHUNK_BYTES` 覆盖，测试使用 1 KiB）；客户端须按该大小切片，只有最后一片可以更短。

curl：

```bash
curl -s -X POST 'https://img.example.com/api/admin/upload/init' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>' \
  -H 'Content-Type: application/json' \
  -d '{"name":"demo.png","size":12345,"type":"image/png"}'
```

副作用：创建临时文件与 `uploads` 行；占用配额与一个并发名额。幂等性：不幂等，每次成功都生成新会话（旧会话由 TTL 回收）。失败：`400/401/403/413/415/429/500/507`。

### `POST /api/admin/upload/chunk?upload_id=<id>&index=<n>`

鉴权：本地会话 Cookie 或网关身份头 + `Origin`（若浏览器发送）。
上传第 `index` 片（从 0 起），`multipart/form-data`，文件字段名 `chunk`。

| 名称 | 位置 | 类型 | 必填 | 说明 |
|---|---|---|---|---|
| `upload_id` | query | string | 是 | 24 位十六进制会话 ID；格式错误 → 400，不存在 → 404 |
| `index` | query | int | 是 | 非负整数（1–6 位）；对应偏移 `index * chunk_size` |
| `chunk` | multipart 文件 | file | 是 | 本片原始字节；长度必须等于 `min(chunk_size, size - index*chunk_size)`，否则 400 |

行为与幂等性：

- 每次请求对该会话的 `.part` 文件持有排他 `flock`，在锁内比较真实文件大小并顺序追加；临时文件真实大小是唯一事实来源（`uploads.received` 仅展示用）。
- **乱序/跳片**：`index` 偏移大于当前已收字节 → `409 {"ok":false,"error":"chunk out of order","expected_index":k,"received":N}`，客户端可用 `expected_index * chunk_size` 计算续传偏移。
- **幂等重试**：若该片已完整落盘（包括不足 4 MiB 的最后一片），返回 `200 {"ok":true,"received":N,"already":true}`，不再校验请求体；因此最后一片重传不会误判乱序。
- 若片内发生半截写入，下一次同 index 请求会截断回该片起点再重收。
- 单片声明与实际长度不符 → `400 {"expected_bytes":want,"got":len}`；空片 → 400；PHP 上传错误（超过 `upload_max_filesize` 等）→ 413 或 400。
- 成功：`200 {"ok":true,"received":N}`，`N` 为追加后的临时文件字节数。

curl（两片示例，默认 4 MiB 分片）：

```bash
dd if=demo.png bs=4194304 count=1 of=chunk0
curl -s -X POST 'https://img.example.com/api/admin/upload/chunk?upload_id=<id>&index=0' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>' \
  -F 'chunk=@chunk0'
```

副作用：追加临时文件、更新 `uploads.received`。失败：`400/401/403/404/409/413/500`。

### `GET /api/admin/upload/status?upload_id=<id>`

鉴权：本地会话 Cookie 或网关身份头（配置时的源站令牌也需合法）。用于客户端失败重试/断点续传前查询真实进度。

| 名称 | 位置 | 类型 | 必填 | 说明 |
|---|---|---|---|---|
| `upload_id` | query | string | 是 | 24 位十六进制会话 ID；格式错误 → 400，不存在/已过期 → 404 |

成功 `200`：

```json
{
  "ok": true,
  "upload_id": "…",
  "received": 8388608,
  "size": 12345678,
  "chunk_size": 4194304,
  "complete": false,
  "upload": {"name": "demo.mp4", "size": 12345678, "kind": "video"}
}
```

`received` 取临时文件真实大小；`complete` 表示 `received >= size`。客户端据此把本地偏移设为 `received` 后继续发后续分片；若 404 则重新 `init`。

curl：

```bash
curl -s 'https://img.example.com/api/admin/upload/status?upload_id=<id>' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>'
```

副作用：无。失败：`400/401/403/404`。

### `POST /api/admin/upload/finish`

鉴权：本地会话 Cookie 或网关身份头 + `Origin`（若浏览器发送）。
请求体 JSON：

| 字段 | 位置 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|---|
| `upload_id` | body | string | 是 | — | 24 位十六进制会话 ID；格式错误 → 400，不存在 → 404 |
| `title` | body | string | 否 | `''` | 标题，清洗控制字符/双向控制符/尖括号并截断至 120 字符 |
| `width` / `height` | body | int | 否 | 0 | 仅视频使用：钳制到 0–20000；图片以服务端解析为准 |
| `duration` | body | number | 否 | 0 | 仅视频使用：有限数值且 0–86400 秒，否则归零 |
| `poster` | body | string | 否 | `''` | 仅视频：`data:image/jpeg;base64,...`，数据 URL ≤ 1.2 MiB；服务端验明 JPEG、像素积 ≤ `SZ_MAX_PIXELS`，用 GD 重新编码并缩放到最长边 ≤960px；无效则忽略 |

服务端流程与失败语义：

1. 检查临时文件存在且真实字节数严格等于会话 `size`；不足 → `409 {"received":actual,"expected":size}`，**保留会话与临时文件**供续传；临时文件丢失 → 400。
2. `fileinfo` 嗅探真实 MIME（缺失时用魔数兜底）并映射为规范扩展名；必须与文件名声明的规范扩展名及会话 `kind` 一致，否则 → `415`，并删除临时文件与 `uploads` 行（丢弃会话）。
3. 图片用 `getimagesize` 校验；无法解析 → 415 并丢弃会话；像素积 > `SZ_MAX_PIXELS`（默认 60,000,000）→ 413 并丢弃会话。
4. 生成唯一 10 位公开 ID，把临时文件 `rename` 到 `data/files/<id>.<ext>`；rename 失败 → 500（保留临时文件与会话，可重试）。
5. 图片生成缩略图（WebP 优先，无 WebP 时 JPEG；失败只记日志，回退原图）；GIF 不做缩略图；视频保存客户端封面（任何失败只记日志，不阻断上传）。
6. 在 `BEGIN IMMEDIATE` 事务内写入 `items` 并删除 `uploads` 会话；数据库写入失败时清理已落盘文件、删除会话并返回 500（不泄露路径/堆栈）。

成功 `200`：

```json
{
  "ok": true,
  "item": {
    "id": "f9jmHtZK3f",
    "kind": "image",
    "ext": "png",
    "mime": "image/png",
    "name": "demo.png",
    "title": "",
    "size": 68,
    "width": 1,
    "height": 1,
    "duration": 0,
    "url": "/i/f9jmHtZK3f.png",
    "thumb": "/t/f9jmHtZK3f",
    "created_at": 1797741376
  }
}
```

`item` 字段与 `GET /api/items` 列表一致。幂等性：成功后会话被删除，重复 finish 返回 404；失败后的重试能力取决于失败点（409 可继续；415/413 需重新上传；500 后若会话仍在可再次 finish）。

curl：

```bash
curl -s -X POST 'https://img.example.com/api/admin/upload/finish' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>' \
  -H 'Content-Type: application/json' \
  -d '{"upload_id":"<id>","title":"","width":1920,"height":1080,"duration":12.5,"poster":""}'
```

副作用：写入 `items`、删除 `uploads` 行与临时文件、生成派生文件。失败：`400/401/403/404/409/413/415/500`。

### `POST /api/admin/delete`

鉴权：本地会话 Cookie 或网关身份头 + `Origin`（若浏览器发送）。
请求体 JSON：`{"id":"f9jmHtZK3f"}`（`id` 必须为 6–32 位字母数字，否则按不存在处理 → 404）。

成功 `200`：

```json
{
  "ok": true,
  "deleted": "f9jmHtZK3f",
  "stats": {"count": 0, "images": 0, "videos": 0, "used": 0, "quota": 996147200, "remaining": 996147200}
}
```

副作用：删除 `items` 行，再删除原文件、缩略图与封面（unlink 失败只记服务端日志，不恢复记录）；响应里的 `stats` 是删除后的存储统计。幂等性：对不存在的 id 返回 `404 {"ok":false,"error":"not found"}`。

curl：

```bash
curl -s -X POST 'https://img.example.com/api/admin/delete' \
  -H 'X-Auth-User: <user>' -H 'X-Shizhen-Origin: <token>' \
  -H 'Content-Type: application/json' \
  -d '{"id":"f9jmHtZK3f"}'
```

失败：`400/401/403/404/500`（不会因 id 已删除产生 5xx）。

---

## 媒体服务

媒体路由无需登录即可访问；上传后的文件固定为公开链接。

### `GET|HEAD /i/<id>.<ext>`

鉴权：无（公开）。返回原始文件（图片或视频）。

- `id` 必须匹配 `[A-Za-z0-9]{6,32}`；`ext` 必须在路径中且与记录一致，否则 `301` 到 `/i/<id>.<ext>`；不存在 → `404`（`text/plain`，`Cache-Control: no-store`）。
- 支持单段 `Range`：`bytes=start-end`、`bytes=start-`、`bytes=-suffix`；命中返回 `206` + `Content-Range: bytes start-end/size`；不合法/不可满足/多段 → `416` + `Content-Range: bytes */<size>`，无正文。
- 响应头：`Content-Type`（按规范扩展名）、`Accept-Ranges: bytes`、`Content-Length`、`Cache-Control: public, max-age=31536000, immutable`、`X-Content-Type-Options: nosniff`、`Content-Disposition: inline`。
- 加 `?dl=1`（或任意非空、非 `0` 的 `dl` 值）→ `Content-Disposition: attachment; filename="<ASCII 兜底>"; filename*=UTF-8''<percent-encoded>`；文件名取原始名主部 + 规范扩展名，去除引号/路径/CRLF。
- `HEAD` 返回与 GET 相同的状态码和头（含 206/416 语义）但不输出正文。

curl：

```bash
curl -s -i -H 'Range: bytes=0-3' 'https://img.example.com/i/f9jmHtZK3f.png'
curl -s -O -J 'https://img.example.com/i/f9jmHtZK3f.png?dl=1'
```

### `GET|HEAD /t/<id>`

鉴权：无（公开）。返回缩略图或视频封面。

- 图片：存在缩略图（WebP/JPEG）则返回它；否则回退原图（例如 GIF）；均无则 404。
- 视频：返回客户端生成并保存的 JPEG 封面；无封面 → 404。
- 响应头带 `Accept-Ranges`、`Content-Length`、`Cache-Control: public, max-age=31536000, immutable` 与 `nosniff`；同样支持 `HEAD` 与 `416`。

---

## 页面路由

| 方法 | 路径 | 行为 / 鉴权 |
|---|---|---|
| GET/HEAD | `/login` | OIDC 模式：生成 state/nonce/PKCE 并 `302` 到认证中心 authorize 端点；`gateway` 模式：`302` 到 `/_auth/login` |
| GET/HEAD | `/oidc/callback` | OIDC 回调：校验 state 与授权码换 token、验证 id_token、创建本地会话并 `302` 到安全的 `next`；任何失败返回 `401` 简单 HTML 错误页（不泄露细节，仅写服务端固定日志） |
| GET/HEAD | `/logout` | 删除本地会话行、清除 `sz_session` Cookie；OIDC 模式 `302` 到 `/login`，gateway 模式 `302` 到配置的退出地址（默认 `/_auth/logout`） |
| GET/HEAD | `/` | 上传页；未登录 → `302 /login?next=%2F` |
| GET/HEAD | `/upload` | 上传页（与 `/` 相同）；未登录 → `302 /login?next=%2Fupload` |
| GET/HEAD | `/admin` | 管理页；未登录 → `302 /login?next=%2Fadmin` |
| GET/HEAD | `/favicon.ico` | `301` 到 `/assets/favicon.svg` |
| GET/HEAD | `/assets/*` | 静态资源（由 Web 服务器直接提供；不存在则 404） |
| 其他方法 | 页面路径 | `405` + `Allow: GET, HEAD` |
| GET/HEAD | 未知路径 | 404 `notfound` 页面 |

`/login`、`/oidc/callback`、`/logout` 不需要已登录，均为 GET/HEAD。`next` 参数只允许站内相对路径，危险值回退到 `/`。

`/lib/`、`/data/` 由 nginx（以及 Apache `.htaccess` 与测试路由）拒绝，不会进入 PHP 路由。页面响应带 CSP：

```
default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:;
style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self';
object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'
```

以及 `X-Content-Type-Options: nosniff`、`X-Frame-Options: SAMEORIGIN`、`Referrer-Policy: same-origin`、`Permissions-Policy`、`Cache-Control: no-store`。

---

## 数据模型

SQLite 文件：`data/host.sqlite`。连接设置：`busy_timeout=10000` ms、`journal_mode=WAL`（不可用时记日志）、`synchronous=NORMAL`、`foreign_keys=ON`。所有查询使用预处理语句。

### `items`

| 列 | 类型 | 说明 |
|---|---|---|
| `id` | TEXT PK | 10 位公开随机 ID `[A-Za-z0-9]`（无元音字母表），不派生、不转数字 |
| `kind` | TEXT | `image` / `video`（CHECK 约束） |
| `ext` | TEXT | 规范落盘扩展名 |
| `mime` | TEXT | `finfo` 嗅探得到的规范 MIME |
| `name` | TEXT | 清洗后的原始显示文件名 |
| `title` | TEXT | 可选标题，默认 `''` |
| `size` | INTEGER | 原文件字节数 |
| `width`, `height` | INTEGER | 像素；未知为 0 |
| `duration` | REAL | 视频秒数；图片为 0 |
| `thumb_ext` | TEXT | 图片缩略图扩展名（`webp`/`jpg`），无则 `''` |
| `poster_ext` | TEXT | 视频封面扩展名（`jpg`），无则 `''` |
| `created_at` | INTEGER | Unix 时间戳（秒） |

索引：`idx_items_created (created_at DESC, id DESC)`。

### `uploads`

| 列 | 类型 | 说明 |
|---|---|---|
| `id` | TEXT PK | 24 位十六进制上传会话 ID（12 字节随机） |
| `name` | TEXT | 清洗后的声明文件名（用于推断 kind/扩展名） |
| `kind` | TEXT | 由扩展名推断的初始种类 |
| `size` | INTEGER | 声明字节数（计入配额） |
| `received` | INTEGER | 最近一次成功写入的字节数（展示用；实际以临时文件大小为准） |
| `created_at` | INTEGER | Unix 秒；早于 `now - SZ_TMP_TTL` 的会话在下次 init 时回收 |

### `sessions`

| 列 | 类型 | 说明 |
|---|---|---|
| `token_hash` | TEXT PK | 会话令牌的 SHA-256 十六进制摘要（64 字符）；明文令牌只存在于 Cookie |
| `user` | TEXT | 登录用户标识（优先 `preferred_username`，其次 `name`，最后 `sub`） |
| `display` | TEXT | 页面展示名称（当前与 `user` 相同） |
| `created_at` | INTEGER | Unix 时间戳（秒，UTC） |
| `expires_at` | INTEGER | 过期时间（Unix 秒）；默认 `created_at + 604800`（7 天），登录时删除 `expires_at <= now` 的行 |

索引：`idx_sessions_expires (expires_at)`。

## 可配置项

`lib/config.local.php`（返回数组，git 忽略；模板见 `lib/config.local.example.php`）：

| 键 | 默认 | 说明 |
|---|---|---|
| `origin_token` | `''` | 与反代 `X-Shizhen-Origin` 比对；为空时任何模式下都不信任裸 `X-Auth-User` |
| `auth_mode` | `oidc` | `oidc`（标准 OIDC + 本地会话，兼容合法网关头）或 `gateway`（只用网关头，无本地会话） |
| `logout_url` | `''` | 可选退出链接覆盖；空时 `oidc` 用 `/logout`，`gateway` 用 `/_auth/logout` |
| `session_cookie` | `sz_session` | 本地会话 Cookie 名称（字母数字下划线连字符，1–64 字符） |
| `session_ttl` | `604800` | 本地会话有效期（秒，默认 7 天，1 秒–10 年） |
| `session_cookie_secure` | `null` | `null` 按请求协议自动（HTTPS 才 Secure）；可设 `true`/`false` 覆盖 |
| `oidc.issuer` | `''` | 认证中心 issuer（示例 `https://auth.example.test`） |
| `oidc.client_id` | `''` | 已注册客户端 ID |
| `oidc.client_secret` | `''` | 客户端密钥（只放本地配置/环境变量，禁止入库） |
| `oidc.redirect_uri` | `''` | 回调地址（站点根 `/oidc/callback`） |
| `oidc.post_logout_redirect_uri` | `''` | 认证中心登记的回跳地址；本地退出不调用全局 end_session |
| `oidc.allowed_subjects` | `[]` | 允许登录的 `sub` 列表；空数组表示允许任何通过认证的用户 |
| `oidc.scopes` | `openid profile` | 授权 scope（一般无需修改） |
| `oidc.jwks_ttl` | `3600` | JWKS 文件缓存秒数；未知 kid 会强制重取 |
| `title` | `拾帧` | 品牌名（预留） |

环境变量（测试/容器/本地覆盖；非法值回退默认，不做越界放宽）：

| 变量 | 默认 | 约束 |
|---|---|---|
| `SHIZHEN_DATA_DIR` | `<root>/data` | 可写目录；不存在则创建，必须由 Web 服务器屏蔽 |
| `SHIZHEN_MAX_UPLOAD` | 314572800（300 MiB） | 1 KiB–2 GiB |
| `SHIZHEN_QUOTA` | 996147200（950 MiB） | 4 KiB–100 GiB |
| `SHIZHEN_CHUNK_BYTES` | 4194304（4 MiB） | 1 KiB–16 MiB（测试建议 1024） |
| `SHIZHEN_MAX_PIXELS` | 60000000 | 1–100000000 |
| `SHIZHEN_TMP_TTL` | 86400 | 60–2592000 秒 |
| `SHIZHEN_ORIGIN_TOKEN` | — | 覆盖 `origin_token` |
| `SHIZHEN_AUTH_MODE` | `oidc` | `oidc` 或 `gateway` |
| `SHIZHEN_SESSION_TTL` | `604800` | 1–315360000 秒 |
| `SHIZHEN_SESSION_COOKIE` | `sz_session` | 覆盖会话 Cookie 名 |
| `SHIZHEN_SESSION_COOKIE_SECURE` | 自动 | `1/0` 或 `true/false` 覆盖 Secure 判定 |
| `SHIZHEN_OIDC_ISSUER` | — | 覆盖 `oidc.issuer` |
| `SHIZHEN_OIDC_CLIENT_ID` | — | 覆盖 `oidc.client_id` |
| `SHIZHEN_OIDC_CLIENT_SECRET` | — | 覆盖 `oidc.client_secret` |
| `SHIZHEN_OIDC_REDIRECT_URI` | — | 覆盖 `oidc.redirect_uri` |
| `SHIZHEN_OIDC_POST_LOGOUT_REDIRECT_URI` | — | 覆盖 `oidc.post_logout_redirect_uri` |
| `SHIZHEN_OIDC_ALLOWED_SUBJECTS` | — | 逗号分隔的允许 `sub` 列表（空字符串表示允许任意用户） |

并发上限固定为 16 个进行中上传会话（`SZ_MAX_PENDING`）。出站 OIDC 请求优先使用 `curl` 扩展（生产要求），缺失时仅在开发环境回退到 PHP stream（受 `allow_url_fopen` 影响）。
