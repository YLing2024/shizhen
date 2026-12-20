# 拾帧 · SHIZHEN

一个为共享虚拟主机写的私人图床：上传图片和视频，媒体链接公开访问与下载，上传与管理通过标准 OIDC 直连认证中心登录，另保留旧前置网关头认证兼容模式。

背景很具体：一台 PHP 虚拟主机（约 1 GB 空间、无 root、无 ffmpeg、无 Composer、无前端构建链），想把它变成能用的图床，而不是只放一个静态页。拾帧只依赖 PHP 8.2 与常见扩展，全部前后端代码都在这个仓库里。

English summary: a minimal self-hosted image & video hosting tool for shared PHP hosting. No Composer, no build step, no ffmpeg. Standard OIDC login with local sessions, plus legacy reverse-proxy header compatibility; chunked uploads, GD thumbnails, SQLite metadata, Range streaming, and public media links.

## 特性

- **登录认证**：默认 `oidc` 模式，直接对接认证中心的标准 OIDC（Authorization Code + PKCE S256 + state/nonce，ES256 id_token 验签，JWKS 缓存）；本地随机会话令牌只存 SHA-256 哈希。保留 `gateway` 兼容模式（仅信任合法 `X-Auth-User` + `X-Shizhen-Origin` 网关头）。
- **图片与视频**：支持 `jpg / jpeg / png / gif / webp` 与 `mp4 / webm / mov`；单文件上限 300 MB，总容量上限 950 MiB（可配置）。
- **分片上传**：默认 4 MiB 分片，绕过虚拟主机 `post_max_size` 限制；服务端按会话锁顺序追加，支持乱序 409 纠偏、幂等重放（包括不足一片的最后一片）、`status` 查询续传与客户端分片重试。
- **浏览器生成视频封面**：没有 ffmpeg 也能给视频取封面（canvas 抓帧）；服务端只校验并重新编码保存。视频元数据/封面提取失败不会阻断上传。
- **GD 缩略图**：最长边 960px，优先 WebP，无 WebP 时回退 JPEG；遵守 EXIF 方向（内置纯 PHP EXIF 解析，不强制 `exif` 扩展），保留透明通道（JPEG 回退时合成到纸白底）；GIF 不缩略，保留原图。
- **Range 流式播放**：`/i/<id>.<ext>` 支持单段 `Range`（206/416）、`HEAD`、`?dl=1` 下载与不可变缓存头，视频可拖动。
- **媒体公开，其它全部登录**：`/i/`、`/t/` 原图/缩略图/视频、下载公开；`/`、`/upload`、`/admin`、`/api/items` 与 `/api/admin/*` 需要登录。
- **信任边界清晰**：直连部署不依赖代理注入头，应用自己维护 HttpOnly 会话 Cookie；同时兼容旧网关头，但 `origin_token` 为空时任何模式都不信任裸 `X-Auth-User`。公开媒体路由不读取会话/身份头。
- **两个页面**：上传页（`/` 与 `/upload`：拖拽/粘贴/多文件/进度/续传/重试/复制链接）、管理页（`/admin`：统计、分页列表、删除确认）。
- **无外部资源**：没有框架、CDN、外部字体或第三方脚本；系统 Inter + 中文无衬线，暖纸白 `#f6f4ee` 与墨色 `#16150f`。

## 架构与数据流

```
浏览器
  │  GET /i/<id>.<ext>、/t/<id>、/assets/*（公开）
  │  GET /api/items、GET /、/upload、/admin（受保护）
  │  POST /api/admin/upload/{init,chunk,finish}、/api/admin/delete（受保护）
  ▼
虚拟主机 PHP 8.2（index.php，HTTPS 直连或仍经旧网关）
  ├─ GET /login ──302──▶ 认证中心 /authorize（PKCE S256 + state + nonce）
  ├─ GET /oidc/callback ◀─ code ─┘
  │     ├─ POST /token（code + code_verifier + client_secret）
  │     ├─ 验 id_token：ES256 / JWKS（data/oidc-jwks.json 缓存）/ iss / aud / exp / nonce
  │     └─ 写本地会话哈希（SQLite sessions）+ Set-Cookie sz_session ──302──▶ next
  ├─ GET /logout：删本地会话行 + 清 Cookie ──302──▶ /login（不调用全局 end_session）
  ├─ lib/auth.php：会话/网关身份判定、页面 302 登录守卫、API 401 JSON 守卫
  ├─ lib/api.php：JSON、列表、上传状态机、删除
  ├─ /i/*、/t/*（公开）→ lib/serve.php + lib/http.php（Range 文件流）
  └─ /、/upload、/admin → lib/views/*（HTML；/ 与 /upload 同为上传页）
        ├─ lib/oidc.php：OIDC 协议、ES256 验签、发现与 JWKS 缓存
        ├─ lib/db.php：SQLite items / uploads / sessions（WAL）
        ├─ lib/media.php：finfo 嗅探、GD 缩略图、视频封面校验
        └─ lib/http.php：清洗、安全响应头、同源校验、JSON、文件流

存储：data/files/<id>.<ext>       原文件
      data/thumbs/<id>.webp|jpg   图片缩略图
      data/posters/<id>.jpg       视频封面
      data/tmp/<upload_id>.part   分片临时文件（24h 回收）
      data/host.sqlite            元数据、上传会话与本地会话哈希
      data/oidc-jwks.json         认证中心公钥缓存（按 TTL/未知 kid 重取）
```

## 依赖

- PHP 8.2+，扩展：`pdo_sqlite`、`gd`（建议带 WebP/JPEG 支持）、`fileinfo`；OIDC 直连需要 `openssl` 与 `curl`（生产出站 HTTPS 走 curl 扩展，不依赖 `allow_url_fopen`）。
- `mbstring` 可选（缺失时使用纯 PHP 的 UTF-8 截断兜底）；`exif` 不需要。
- Node.js 仅用于 `make lint` 的 `node --check`，运行时不需要。
- 生产 Web 服务器：虚拟主机面板自带 nginx/Apache/LiteSpeed；不需要 Composer、npm、ffmpeg。

## 部署到共享虚拟主机（OIDC 直连，推荐）

直连拓扑：

```
浏览器 ──https──▶ 虚拟主机（域名 A 记录直接解析到主机 IP）
                    │ 面板签发并启用 SSL
                    ▼
                  PHP 8.2 站点根 index.php ──https──▶ 认证中心 OIDC 端点
```

### 1. 上传文件

把以下路径上传到站点根目录：

```
index.php
lib/          （config.local.php 按部署生成，不要上传示例里的占位配置）
assets/
```

`tests/`、`docs/`、`README.md`、`LICENSE`、`Makefile`、`scripts/` 不需要上传到生产站点。`data/` 不需要预建，首次请求会自建并写入 `.htaccess`。

### 2. 域名与证书（主机面板）

1. 在 DNS 为图床域名添加指向虚拟主机 IP 的 `A` 记录（即面板给出的主机 IP；本文档用 `img.example.test` 与 `<host-ip>` 占位），等待解析生效；确认域名不再指向旧前置网关/代理。
2. 在虚拟主机面板为该域名签发并启用 SSL 证书，强制 HTTPS。应用在 HTTPS 请求下自动给 `sz_session` 加 `Secure`；如面板 TLS 终止未把 HTTPS 变量传给 PHP，请在本地配置显式设 `'session_cookie_secure' => true`。
3. 确认 PHP 版本为 8.2+，启用 `pdo_sqlite`、`gd`、`fileinfo`、`curl`、`openssl`。

### 3. 伪静态与屏蔽规则

`data/`、`lib/` 必须在 Web 服务器层屏蔽；静态文件直接提供，其余路径交给 `index.php`。Apache/面板环境依赖已提交的 `lib/.htaccess` 与运行时生成的 `data/.htaccess`；nginx 可参考：

```nginx
location ^~ /assets/ { try_files $uri =404; expires 30d; add_header Cache-Control "public"; }
location ^~ /data/ { deny all; return 404; }
location ^~ /lib/  { deny all; return 404; }
location = /data   { return 404; }
location = /lib    { return 404; }
location ~ /\.     { deny all; }
location / {
    try_files $uri /index.php?$query_string;
}
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass <php-fpm-sock>;
}
```

### 4. 在认证中心登记客户端

- Issuer：认证中心根地址（示例 `https://auth.example.test`），discovery 位于 `/.well-known/openid-configuration`。
- 回调地址（redirect_uri）：`https://img.example.test/oidc/callback`。
- 登出回跳（post_logout_redirect_uri）：`https://img.example.test/`（应用本机 `/logout` 不调用全局 `end_session`，此值仅保持登记一致）。
- 授权类型：`code`；PKCE `S256`；`token_endpoint_auth_methods` 可为 `client_secret_post`/`client_secret_basic`/`none`。
- `id_token` 签名算法：`ES256`；scope 至少包含 `openid profile`（用于 `preferred_username`/`name`）。
- 记录 `client_id` 与 `client_secret`（密钥只写入服务器本地 `lib/config.local.php`，不进仓库）。若只允许单个用户，将允许的 `sub` 填入 `oidc.allowed_subjects`。

### 5. 本地配置

复制 `lib/config.local.example.php` 为 `lib/config.local.php`（git 忽略），至少填写：

```php
<?php
if (!defined('SHIZHEN')) { http_response_code(404); exit; }
return [
    'auth_mode' => 'oidc',
    'oidc' => [
        'issuer' => 'https://auth.example.test',
        'client_id' => '<client-id>',
        'client_secret' => '<client-secret>',
        'redirect_uri' => 'https://img.example.test/oidc/callback',
        'post_logout_redirect_uri' => 'https://img.example.test/',
        'allowed_subjects' => ['<subject>'],
    ],
    'title' => '拾帧',
];
```

可选：`session_cookie`（默认 `sz_session`）、`session_ttl`（默认 604800 秒即 7 天）、`session_cookie_secure`（默认 `null` 按 HTTPS 自动）、`logout_url`。环境变量 `SHIZHEN_OIDC_ISSUER`、`SHIZHEN_OIDC_CLIENT_ID`、`SHIZHEN_OIDC_CLIENT_SECRET`、`SHIZHEN_OIDC_REDIRECT_URI`、`SHIZHEN_OIDC_ALLOWED_SUBJECTS`、`SHIZHEN_AUTH_MODE`、`SHIZHEN_SESSION_TTL` 等可覆盖本地配置（详见 `docs/API.md`）。`origin_token` 在直连模式下可留空；留空时不会信任任何裸 `X-Auth-User`。

### 6. 验证登录

访问 `https://img.example.test/`：未登录应 `302` 到 `/login?next=%2F`，再跳转到认证中心；登录后回调 `https://img.example.test/oidc/callback`，成功后回到上传页，Cookie 带 `HttpOnly`、`SameSite=Lax`、`Path=/` 与 `Secure`（HTTPS）。`/logout` 只删除本站会话并清 Cookie，不影响其他站点。

## 旧网关兼容模式

前置 nginx + Auth Gateway 在 DNS 切换完成前仍可使用：

```
浏览器 ──https──▶ 前置 nginx / Auth Gateway ──http(Host: 业务域名)──▶ 虚拟主机（PHP）
                 登录、会话、注入 X-Auth-User / X-Shizhen-Origin
```

- **双模式过渡**：保持默认 `auth_mode => 'oidc'` 并配置 `origin_token`，应用优先使用本地会话 Cookie；请求若带合法 `X-Auth-User` + `X-Shizhen-Origin` 也视为已登录。同一个部署可同时通过直连 OIDC 和旧网关头访问。
- **纯网关模式**：设 `auth_mode => 'gateway'`，只用网关头，不读取/创建本地会话；`/login` 会 `302` 到 `/_auth/login`，页面头部退出链接为 `/_auth/logout`（可用 `logout_url` 覆盖）。
- **令牌要求**：两种模式都要求 `origin_token` 非空且 `X-Shizhen-Origin` 匹配才信任 `X-Auth-User`；`origin_token` 为空时不信任裸 `X-Auth-User`（API 401、页面 302）。
- 前置代理必须覆盖客户端自带的同名头：

```nginx
proxy_set_header Host $host;
proxy_set_header X-Auth-User $auth_user;
proxy_set_header X-Shizhen-Origin <token>;
```

子路径网关部署时仍需用结尾斜杠的 `proxy_pass` 剥掉子路径前缀，让源站看到 `/`、`/api/...` 等根相对路径。

## 受保护与公开路由

| 路径 | 说明 |
|---|---|
| `/login`、`/oidc/callback`、`/logout` | 登录入口、OIDC 回调、单站退出；无需已登录 |
| `/`、`/upload` | 上传页；未登录 `302 /login?next=...` |
| `/admin` | 管理页；未登录 `302 /login?next=...` |
| `/api/items` | 管理页列表（未登录 401 JSON） |
| `/api/admin/` | 统计、上传 init/chunk/status/finish、删除（未登录 401 JSON） |
| `/i/<id>.<ext>`、`/t/<id>` | 公开媒体；不需要登录 |
| `/assets/*`、`/favicon.ico` | 静态资源与图标跳转 |

## 本地开发

```bash
# 仓库根目录执行；tests/router.php 模拟 nginx 的 static + 前端控制器路由
SHIZHEN_AUTH_MODE=gateway SHIZHEN_ORIGIN_TOKEN=dev-token \
  php -S localhost:8080 tests/router.php
```

本地未配置 OIDC 时可用网关模式预览：给受保护页面与接口加 `X-Auth-User: dev` 与 `X-Shizhen-Origin: dev-token`：

```bash
curl -s -X POST http://localhost:8080/api/admin/upload/init \
  -H 'X-Auth-User: dev' -H 'X-Shizhen-Origin: dev-token' \
  -H 'Content-Type: application/json' \
  -d '{"name":"demo.png","size":12345,"type":"image/png"}'
```

要预览页面，可在浏览器开发工具或本地反代里加上这两个头。注意 `origin_token` 留空时只加 `X-Auth-User` 不再生效。OIDC 模式本地联调可把 `oidc.issuer` 指向本地 mock 提供方（测试里有实现，见 `tests/mock_oidc.php`）。

## 测试与门禁

```bash
make lint        # php -l 全部 .php + node --check 全部 .js
make docs-check  # 对照 lib/api.php 路由与 docs/API.md 端点
make test        # 单元 + OIDC + PHP 内置 server 真实 HTTP 集成测试
make check       # lint + docs-check + test，全部退出码 0
```

- 测试不需要外网、真实域名或真实 php.ini 上传上限：OIDC 测试启动本地 mock 提供方与本地 PHP 服务（仅 127.0.0.1，端口自动选空闲高位端口），数据写在系统临时目录并在结束时清理子进程与临时文件；媒体夹具由 GD 在测试里生成。
- `tests/oidc.php` 覆盖：state 不匹配、code 换 token + PKCE、ES256 验签成功/失败、iss/aud/exp/nonce/alg 校验、allowed_subjects、JWKS 文件缓存与过期重取、本地会话哈希存储与 TTL、session Cookie 属性（HttpOnly/SameSite/Path/Secure 可配置）、会话过期/不存在、退出删行清 Cookie、`next` 开放重定向拦截，以及网关兼容头与 tokenless 裸头拒绝。
- 集成测试覆盖：鉴权 401/403/302、上传页与列表受保护、公开媒体路由免鉴权、已下线接口 404、Origin 校验、init→多片→status→finish→列表→原图/缩略图→Range 206/416→HEAD/下载→删除、伪造媒体/后缀不符/超大像素/超配额/乱序分片/最后一片幂等重传、视频封面失败不阻断、in-flight 配额计入。
- 文档机检脚本 `scripts/check-api-docs.php` 提取 `lib/api.php` 的 `if ($path === ...)` 路由表并与 `docs/API.md` 的端点标题双向比对，任何一边缺漏都会非零退出。
- 详细接口见 [docs/API.md](docs/API.md)，页面/脚本/无障碍约定见 [docs/UI.md](docs/UI.md)。

## 目录结构

```
index.php                 前端控制器入口
lib/
  bootstrap.php           路由、页面守卫、视图渲染、异常兜底
  config.php              常量与可调限制（环境变量覆盖）
  config.local.example.php 本地配置模板（不含真实域名/密钥）
  .htaccess               Apache 下屏蔽 lib/
  auth.php                认证模式、本地会话存储、身份判定与登录/API 守卫
  oidc.php                OIDC 流程、PKCE、ES256 验签、JWKS 缓存、/login 与回调
  http.php                JSON/响应头/同源校验/清洗/Range 解析/文件流
  api.php                 列表/统计/分片上传/完成/删除
  serve.php               /i/、/t/ 媒体读取
  media.php               MIME 嗅探、GD 缩略图、EXIF 解析、视频封面校验
  db.php                  SQLite schema（items/uploads/sessions）、WAL 与查询
  views/                  header/footer/upload/admin/notfound
assets/
  app.css                 设计变量、头部、布局、按钮、页脚
  pages.css               上传队列、管理表格与弹窗
  common.js               SZ.el/api/toast/copy/format/AuthError
  upload.js               上传队列、视频封面、分片重试与续传
  admin.js                管理页统计、列表、复制、删除确认
  logo.svg / favicon.svg  标志与站点图标
docs/                     API.md、UI.md
scripts/check-api-docs.php 文档路由机检
tests/                    lib、http_lib、router、mock_oidc、unit、oidc、integration、http 与 run
data/                     运行时生成（git 忽略）
```

## 安全模型

1. **登录与会话**：默认走标准 OIDC 直连；`state`/`nonce`/`code_verifier` 放在独立原生会话且一次性消费；回调严格校验 state、PKCE、ES256 签名（JWKS 缓存）、iss/aud/exp（60 秒偏差）/nonce 与 allowed_subjects；失败只记固定服务端日志并显示通用 401 页。本地会话仅保存随机令牌的 SHA-256 哈希，Cookie 为 HttpOnly/SameSite=Lax/Path=/，HTTPS 下 Secure。
2. **网关兼容边界**：只有配置了 `origin_token` 且 `X-Shizhen-Origin` 匹配时才信任 `X-Auth-User`；`origin_token` 为空时不信任裸头。`gateway` 模式不读写本地会话。`oidc` 模式本地会话优先于网关头。
3. **文件访问边界**：`data/`、`lib/` 在 nginx、Apache `.htaccess` 与前端路由三层屏蔽；媒体只通过随机 ID 的 `/i/`、`/t/` 路由提供，不使用用户文件名拼路径。
4. **上传校验**：扩展名只用于 init 阶段声明；finish 用 `finfo` 嗅探真实 MIME，要求与扩展名、声明的 kind 一致；拒绝空文件、超大声明、超大像素（解压炸弹）、超配额与同时进行会话过多；GIF 不做有损动画缩略。
5. **Web 安全**：写接口校验 `Origin` 与 `Host` 同源；所有 SQL 参数化；随机 ID/令牌使用 CSPRNG；输出统一 JSON 转义 / DOM `textContent`；响应带 CSP、`nosniff`、`X-Frame-Options`、`Referrer-Policy`、`Permissions-Policy`，不返回堆栈、token 或内部路径。
6. **错误语义**：API 未登录 401 JSON，页面未登录 302 `/login`，网关令牌缺失/不匹配 403，OIDC 回调失败 401 简单错误页，跨域 POST 403，乱序分片 409，文件/像素/配额超限 413/507，伪造媒体或后缀不符 415；详见 `docs/API.md`。

## 已知限制

- **不做转码**：视频需要浏览器可播放的封装与编码；服务端只保存客户端生成的封面，不解析视频时长/宽高（由浏览器上报并在服务端限幅）。
- **单用户模型**：所有登录用户共享同一个媒体库，记录不保存上传者。建议用 `allowed_subjects` 限定允许登录的认证中心用户。
- **媒体公开**：`/i/`、`/t/` 与静态资源无需登录即可访问。
- **会话为固定期限**：默认 7 天，不做滑动续期；到期后下一次 API 请求返回 401，前端提示重新登录。退出只删本站会话，不调用认证中心全局 `end_session`。
- **认证中心可用性**：OIDC 登录与 JWKS 获取依赖认证中心；JWKS 缓存到 `data/oidc-jwks.json`，认证中心短暂不可用时已缓存密钥仍可验签，缓存过期后无法登录。
- **配额按本地统计**：`used` 为原始文件大小 + 当前缩略图/封面目录大小，不包含 SQLite 与日志；依赖宿主 1 GB 硬限制兜底。删除后缓存或外部副本不在管理范围。
- **依赖 SQLite**：单机单实例，不适合高并发多写入；WAL 与 `busy_timeout` 面向私人小图床。
- **视频元数据来自客户端**：无 ffmpeg 无法在服务端验证时长/编码；上传接口对数值范围做了限幅，但封面/时长可能为零。
- **GIF 不缩略**：管理页缩略图会直接加载 GIF 原图，较大动图可能较慢；这是为了保留动画的有意取舍。
- **glibc/权限依赖**：`data/` 必须对 PHP 进程可写；只支持单实例部署，不支持多台机器共享同一个 `data/`。

## License

[MIT](LICENSE) © 2026 Yunling Zhang
