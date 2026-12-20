# 拾帧 · SHIZHEN

一个为共享虚拟主机写的私人图床：上传图片和视频，媒体链接公开访问与下载，上传与管理通过前置网关接入单点登录。

背景很具体：一台 PHP 虚拟主机（约 1 GB 空间、无 root、无 ffmpeg、无 Composer、无前端构建链），想把它变成能用的图床，而不是只放一个静态页。拾帧只依赖 PHP 8.2 与三个常见扩展，全部前后端代码都在这个仓库里。

English summary: a minimal self-hosted image & video hosting tool for shared PHP hosting. No Composer, no build step, no ffmpeg. Chunked uploads, GD thumbnails, SQLite metadata, Range streaming, public media links, and reverse-proxy header authentication.

## 特性

- **图片与视频**：支持 `jpg / jpeg / png / gif / webp` 与 `mp4 / webm / mov`；单文件上限 300 MB，总容量上限 950 MiB（可配置）。
- **分片上传**：默认 4 MiB 分片，绕过虚拟主机 `post_max_size` 限制；服务端按会话锁顺序追加，支持乱序 409 纠偏、幂等重放（包括不足一片的最后一片）、`status` 查询续传与客户端分片重试。
- **浏览器生成视频封面**：没有 ffmpeg 也能给视频取封面（canvas 抓帧）；服务端只校验并重新编码保存。视频元数据/封面提取失败不会阻断上传。
- **GD 缩略图**：最长边 960px，优先 WebP，无 WebP 时回退 JPEG；遵守 EXIF 方向（内置纯 PHP EXIF 解析，不强制 `exif` 扩展），保留透明通道（JPEG 回退时合成到纸白底）；GIF 不缩略，保留原图。
- **Range 流式播放**：`/i/<id>.<ext>` 支持单段 `Range`（206/416）、`HEAD`、`?dl=1` 下载与不可变缓存头，视频可拖动。
- **媒体链接公开，其它全部登录**：`/i/`、`/t/` 原图/缩略图/视频、下载公开；`/`、`/upload`、`/admin`、`/api/items` 与 `/api/admin/*` 需要身份头。
- **信任边界清晰**：身份由前置代理注入（`X-Auth-User`），另有共享源站令牌（`X-Shizhen-Origin`）防止绕过网关直连源站伪造身份；公开媒体路由不读取也不要求这两个头。
- **两个页面**：上传页（`/` 与 `/upload`：拖拽/粘贴/多文件/进度/续传/重试/复制链接）、管理页（`/admin`：统计、分页列表、删除确认）。
- **无外部资源**：没有框架、CDN、外部字体或第三方脚本；系统 Inter + 中文无衬线，暖纸白 `#f6f4ee` 与墨色 `#16150f`。

## 架构与数据流

```
浏览器
  │  GET /i/<id>.<ext>、/t/<id>、/assets/*（公开）
  │  GET /api/items、GET /、/upload、/admin（受保护）
  │  POST /api/admin/upload/{init,chunk,finish}、/api/admin/delete（受保护）
  ▼
前置 nginx + Auth Gateway
  │  校验登录，注入 X-Auth-User 与 X-Shizhen-Origin，保留 Host
  ▼
站点根 index.php
  └─ lib/bootstrap.php 路由（解析 REQUEST_URI）
       ├─ /api/* → lib/api.php（JSON、列表、上传状态机、删除）
       ├─ /i/*、/t/* → lib/serve.php + lib/http.php（Range 文件流）
       └─ /、/upload、/admin → lib/views/*（HTML；/ 与 /upload 同为上传页）
             ├─ lib/db.php：SQLite items / uploads（WAL）
             ├─ lib/media.php：finfo 嗅探、GD 缩略图、视频封面校验
             └─ lib/http.php：身份/Origin 校验、清洗、安全响应头

存储：data/files/<id>.<ext>   原文件
      data/thumbs/<id>.webp|jpg 图片缩略图
      data/posters/<id>.jpg    视频封面
      data/tmp/<upload_id>.part 分片临时文件（24h 回收）
      data/host.sqlite         元数据和上传会话
```

## 依赖

- PHP 8.2+，扩展：`pdo_sqlite`、`gd`（建议带 WebP/JPEG 支持）、`fileinfo`。
- `mbstring` 可选（缺失时使用纯 PHP 的 UTF-8 截断兜底）；`exif` 不需要。
- Node.js 仅用于 `make lint` 的 `node --check`，运行时不需要。
- 生产 Web 服务器：nginx（或 Apache 配合 `.htaccess`）；不需要 Composer、npm、ffmpeg。

## 部署到共享虚拟主机（nginx）

参考拓扑：

```
浏览器 ──https──▶ 前置 nginx / Auth Gateway ──http(Host: 业务域名)──▶ 虚拟主机（PHP）
                 登录、会话、注入 X-Auth-User / X-Shizhen-Origin
```

### 1. 上传文件

把以下路径上传到站点根目录：

```
index.php
lib/          （config.local.php 按部署生成，不要上传示例里的占位密钥）
assets/
```

`tests/`、`docs/`、`README.md`、`LICENSE`、`Makefile`、`scripts/` 不需要上传到生产站点。`data/` 不需要预建，首次请求会自建并写入 `.htaccess`。

### 2. nginx 伪静态与屏蔽规则

`data/`、`lib/` 必须在 Web 服务器层屏蔽；`/i/`、`/t/` 与页面路由交给 `index.php`：

```nginx
# 静态资源用 ^~ 前缀，避免被共享主机面板的静态正则抢先匹配
location ^~ /assets/ { try_files $uri =404; expires 30d; add_header Cache-Control "public"; }

# 编排数据与后端代码绝不直接暴露
location ^~ /data/ { deny all; return 404; }
location ^~ /lib/  { deny all; return 404; }
location = /data   { return 404; }
location = /lib    { return 404; }
location ~ /\.     { deny all; }

# 媒体与页面统一走前端控制器
location / {
    try_files $uri /index.php?$query_string;
}

# PHP-FPM（按虚拟主机面板实际 socket/版本替换）
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param HTTP_X_AUTH_USER $http_x_auth_user;
    fastcgi_param HTTP_X_SHIZHEN_ORIGIN $http_x_shizhen_origin;
    fastcgi_pass <php-fpm-sock>;
}
```

如果面板提供「伪静态规则 / Nginx 规则」输入框，把上面的 `location` 片段贴进去。Apache 环境依赖已提交的 `lib/.htaccess` 与运行时生成的 `data/.htaccess`；生产仍建议在 vhost 层再屏蔽一次。

### 3. 本地配置：源站令牌

复制 `lib/config.local.example.php` 为 `lib/config.local.php`，把 `origin_token` 换成随机长串（例如 `openssl rand -hex 24`）：

- 设置了 `origin_token` 时，受保护页面与 `/api/admin/*` 必须同时具备合法 `X-Auth-User` 与 `X-Shizhen-Origin: <token>`；缺/错用户名 → 401，缺少或错误的令牌 → 403。
- 留空则退化为只校验 `X-Auth-User`，**仅限本地开发或源站不可直连的环境**。
- 环境变量 `SHIZHEN_ORIGIN_TOKEN` 会覆盖文件里的值；`SHIZHEN_DATA_DIR` 等测试/容器开关见 `docs/API.md`。

前置代理转发时注入并覆盖（不要让客户端自带的同名头透传）：

```nginx
proxy_set_header Host $host;
proxy_set_header X-Auth-User $auth_user;
proxy_set_header X-Shizhen-Origin $shizhen_origin;
```

### 4. 子路径前置网关模型

如果站点挂在主站的子路径（例如 `https://example.com/shizhen/`），由前置网关对外暴露子路径、对内转发到源站根路径：

```nginx
location /shizhen/ {
    proxy_pass http://origin.example.com/;   # 结尾斜杠剥掉 /shizhen/ 前缀
    proxy_set_header Host origin.example.com;
    proxy_set_header X-Auth-User $auth_user;
    proxy_set_header X-Shizhen-Origin <token>;
}
```

应用内部所有链接都是根相对路径（`/assets/...`、`/api/...`、`/i/...`），因此前置网关必须用结尾斜杠的 `proxy_pass` 剥掉前缀，让源站看到 `/`、`/api/...` 等原始路径；若不能剥前缀，请把站点挂到独立子域名的根路径。无论哪种形态，源站只信任带正确 `X-Shizhen-Origin` 的请求。

### 5. 受保护路由

| 路径 | 说明 |
|---|---|
| `/`、`/upload` | 上传页（PHP 侧也会校验身份，未通过返回 403 页面） |
| `/admin` | 管理页（同上） |
| `/api/items` | 管理页列表（需要身份头） |
| `/api/admin/` | 统计、上传 init/chunk/status/finish、删除 |

其余全部公开：`/i/`、`/t/`、静态资源（`/assets/*`）与 `/favicon.ico` 跳转。公开媒体路由不读取查询参数里的身份信息，也不信任 Cookie。

## 本地开发

```bash
# 仓库根目录执行；tests/router.php 模拟 nginx 的 static + 前端控制器路由
php -S localhost:8080 tests/router.php
```

打开 `http://localhost:8080/` 即上传页（未带身份会看到 403 页面）。本地未配置 `origin_token` 时，直接给受保护页面与接口加 `X-Auth-User` 头即可：

```bash
curl -s -X POST http://localhost:8080/api/admin/upload/init \
  -H 'X-Auth-User: dev' -H 'Content-Type: application/json' \
  -d '{"name":"demo.png","size":12345,"type":"image/png"}'
```

要预览受保护页面，可在本地反代里注入 `X-Auth-User`，或在浏览器开发工具/反向代理中加上该头。

## 测试与门禁

```bash
make lint        # php -l 全部 .php + node --check 全部 .js
make docs-check  # 对照 lib/api.php 路由与 docs/API.md 端点
make test        # 单元测试 + PHP 内置 server 真实 HTTP 集成测试
make check       # lint + docs-check + test，全部退出码 0
```

- 测试不需要外网、真实域名或真实 php.ini 上传上限：内置 server 使用 `-d upload_max_filesize` 等临时参数，媒体夹具由 GD 在测试里生成，测试使用 1–8 KiB 小分片，端口默认 `18080` 或随机高位端口（可用 `SHIZHEN_TEST_PORT` / `SHIZHEN_PORT` 指定），数据写在系统临时目录并在结束时清理子进程与临时文件。
- 集成测试覆盖：鉴权 401/403、上传页与列表受保护、媒体路由免鉴权、已下线接口 404、Origin 校验、init→多片→status→finish→列表→原图/缩略图→Range 206/416→HEAD/下载→删除、伪造媒体/后缀不符/超大像素/超配额/乱序分片/最后一片幂等重传、视频封面失败不阻断、in-flight 配额计入。
- 文档机检脚本 `scripts/check-api-docs.php` 提取 `lib/api.php` 的 `if ($path === ...)` 路由表并与 `docs/API.md` 的端点标题双向比对，任何一边缺漏都会非零退出。
- 详细接口见 [docs/API.md](docs/API.md)，页面/脚本/无障碍约定见 [docs/UI.md](docs/UI.md)。

## 目录结构

```
index.php                 前端控制器入口
lib/
  bootstrap.php           路由、视图渲染、异常兜底
  config.php              常量与可调限制（环境变量覆盖）
  config.local.example.php 本地配置模板（不含真实密钥）
  .htaccess               Apache 下屏蔽 lib/
  http.php                JSON/响应头/身份与 Origin 校验/清洗/Range 解析/文件流
  api.php                 列表/统计/分片上传/完成/删除
  serve.php               /i/、/t/ 媒体读取
  media.php               MIME 嗅探、GD 缩略图、EXIF 解析、视频封面校验
  db.php                  SQLite schema、WAL 与查询
  views/                  header/footer/upload/admin/forbidden/notfound
assets/
  app.css                 设计变量、头部、布局、按钮、页脚
  pages.css               上传队列、管理表格与弹窗
  common.js               SZ.el/api/toast/copy/format/AuthError
  upload.js               上传队列、视频封面、分片重试与续传
  admin.js                管理页统计、列表、复制、删除确认
  logo.svg / favicon.svg  标志与站点图标
docs/                     API.md、UI.md
scripts/check-api-docs.php 文档路由机检
tests/                    lib、http_lib、router、unit、integration、http 与 run
data/                     运行时生成（git 忽略）
```

## 安全模型

1. **受保护路由由前置网关负责登录**；PHP 侧只信 `X-Auth-User`（加上已配置的 `X-Shizhen-Origin`）。公开媒体路由不信任这两个头。
2. **直连源站风险**：源站共享主机可能被直接访问，攻击者可以伪造 `Host` 与 `X-Auth-User`。生产**必须**设置 `origin_token`，并在网关转发时用 `proxy_set_header` 覆盖身份头，防止客户端自带的同名头穿透。
3. **文件访问边界**：`data/`、`lib/` 在 nginx、Apache `.htaccess` 与前端路由三层屏蔽；媒体只通过随机 ID 的 `/i/`、`/t/` 路由提供，不使用用户文件名拼路径。
4. **上传校验**：扩展名只用于 init 阶段声明；finish 用 `finfo` 嗅探真实 MIME，要求与扩展名、声明的 kind 一致；拒绝空文件、超大声明、超大像素（解压炸弹）、超配额与同时进行会话过多；GIF 不做有损动画缩略。
5. **Web 安全**：写接口校验 `Origin` 与 `Host` 同源；所有 SQL 参数化；随机 ID 使用 CSPRNG；输出统一 JSON 转义 / DOM `textContent`；响应带 CSP、`nosniff`、`X-Frame-Options`、`Referrer-Policy`、`Permissions-Policy`，不返回堆栈或内部路径。
6. **错误语义**：缺少身份 401，网关令牌错误 403，跨域 POST 403，乱序分片 409，文件/像素/配额超限 413/507，伪造媒体或后缀不符 415；详见 `docs/API.md`。

## 已知限制

- **不做转码**：视频需要浏览器可播放的封装与编码；服务端只保存客户端生成的封面，不解析视频时长/宽高（由浏览器上报并在服务端限幅）。
- **单用户模型**：所有通过网关登录的用户共享同一个媒体库，记录不保存上传者；不提供多用户/权限组。
- **配额按本地统计**：`used` 为原始文件大小 + 当前缩略图/封面目录大小，不包含 SQLite 与日志；依赖宿主 1 GB 硬限制兜底。删除后缓存或外部副本不在管理范围。
- **依赖 SQLite**：单机单实例，不适合高并发多写入；WAL 与 `busy_timeout` 面向私人小图床。
- **视频元数据来自客户端**：无 ffmpeg 无法在服务端验证时长/编码；上传接口对数值范围做了限幅，但封面/时长可能为零。
- **GIF 不缩略**：管理页缩略图会直接加载 GIF 原图，较大动图可能较慢；这是为了保留动画的有意取舍。
- **glibc/权限依赖**：`data/` 必须对 PHP 进程可写；只支持单实例部署，不支持多台机器共享同一个 `data/`。

## License

[MIT](LICENSE) © 2026 Yunling Zhang
