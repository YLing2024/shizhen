# 前端与页面约定

三个页面共享同一套 chrome（`lib/views/header.php` + `footer.php`），没有框架、没有构建步骤。脚本按页面以普通 `<script src>` 加载，CSP 只允许同源脚本，不使用内联事件、CDN、外部字体或内联 SVG 以外的图片资源。

## 视觉基线

| Token | 值 | 用途 |
|---|---|---|
| `--paper` | `#f6f4ee` | 页面底色（暖纸白） |
| `--paper-raise` | `#fbfaf6` | 浮层 / 上传区域 |
| `--paper-sunk` | `#ede9df` | 占位块、缩略图底 |
| `--ink` | `#16150f` | 主墨色 |
| `--ink-soft` | `#3e3b32` | 次级文字 |
| `--muted` | `#6b6558` | 说明/元信息（对暖纸白约 5:1 对比度） |
| `--line` / `--line-strong` | `#ded8ca` / `#c3bcab` | 细分隔线 |
| `--danger` | `#a4341f` | 删除操作 |

- 字体：`Inter`、`Helvetica Neue`、`PingFang SC`、`Noto Sans SC`、系统 sans；等宽用系统 mono。不加载外部字体。
- 形状：3px 小圆角、1px 细线；按钮为墨色实心或细线描边两态；只有灯箱与卡片 hover 信息遮罩使用轻量渐变。
- 无 emoji、无营销文案。Logo 是两枚错位叠放的画框 + 镜头圆（`header.php` 内联 SVG、`assets/logo.svg`、`assets/favicon.svg`）。
- 样式拆成两份：`assets/app.css`（变量、重置、头部导航、布局、按钮、页脚、全局响应式/动效）与 `assets/pages.css`（图库/灯箱、上传队列、统计与表格、弹窗及页面断点）。

## 公共 helpers（`assets/common.js`）

暴露 `window.SZ`：

| 方法 | 说明 |
|---|---|
| `SZ.el(tag, props, children)` | 创建元素；`text` 走 `textContent`，`on*` 绑定监听器，不拼 `innerHTML` |
| `SZ.api(path, {method, body, headers})` | 同源 `fetch`，校验 JSON 与重定向；网关把请求弹到 HTML 登录页或返回 401 时抛 `AuthError`，其余错误带 `status` 与服务端消息 |
| `SZ.copyText(text)` | 优先 `navigator.clipboard`（安全上下文），降级 textarea/execCommand；返回 Promise |
| `SZ.toast(msg, kind)` | 底部提示，默认 2.2s，`kind='error'` 为 3.2s + 危险色 + `aria-live=assertive` |
| `SZ.fmtBytes/Date/Duration` | 二进制单位、`YYYY-MM-DD HH:mm`（本地时区）、`m:ss` / `h:mm:ss` |
| `SZ.isAuthError / loginNotice` | 统一识别登录过期并给出“重新登录”文案 |
| `SZ.brandMark` | 内联画框 SVG 创建器 |

## 图库 `/`（`assets/gallery.js`）

- 数据：`GET /api/public/list?limit=48&offset=N`；「继续加载」按 offset 追加，空态 `#gallery-empty` 提供「去上传」入口；`lede` 显示总数。
- 布局：CSS `columns` 3/2/1 响应式瀑布流；卡片为 `<button class="tile">`。缩略图 `loading=lazy`，视频显示播放圆钮与时长，卡片带完整 `aria-label`。
- 灯箱（JS 动态建于页面）：`role=dialog` + `aria-modal=true` + `aria-labelledby`；顶栏文件名 + 复制链接 + 下载 + 关闭；底部信息（尺寸/时长/大小/日期）+ 上一件/下一件。
  - 键盘：`Esc` 关闭，`←`/`→` 切换；焦点限制在灯箱内，打开时聚焦关闭按钮，关闭后焦点回到触发卡片；点击背景关闭；打开时锁定 `body` 滚动。
  - 视频使用 `<video controls autoplay playsinline preload=metadata poster=…>`；切换/关闭时暂停并清空节点。
  - 下载链接为 `/i/<id>.<ext>?dl=1`。
- 数据或网络错误以 toast 提示，不破坏已有网格。

## 上传 `/upload`（`assets/upload.js`）

- 入口：点击 drop 区、Enter/Space、拖拽（`dragenter/over/leave/drop` 计数防抖）、`paste` 剪贴板文件；剪贴板/无扩展名但有 MIME 的文件会补全安全文件名。
- 队列：逐个串行上传；每项展示 56px 缩略图、名称、大小、进度条（`role=progressbar` 同步 `aria-valuenow`）、状态；顶部汇总数量/完成/进行中/失败。前端先拒绝不支持类型、空文件与 >300 MB。
- 流程：
  1. 视频先做 `inspectVideo()`：读取元数据取宽高/时长，`currentTime` 跳到片头附近用 canvas 抓 JPEG 作 poster（≤960px 宽，9s 超时）；失败/超时返回空元数据，不阻断上传。
  2. 若该项已有 `upload_id`（失败重试），先 `GET /api/admin/upload/status` 获取真实 `received` 并从该偏移续传；404 才重新 `init`。
  3. `POST /api/admin/upload/init` 拿 `upload_id` 与 `chunk_size`。
  4. 顺序 `POST /api/admin/upload/chunk?upload_id=..&index=..`（`FormData.chunk`）：网络错误/5xx/429/408 自动指数退避重试最多 4 次；409 带 `expected_index` 时按 `expected_index * chunk_size` 续传；401/302/HTML 响应视为登录过期。
  5. `POST /api/admin/upload/finish` 传 `poster/width/height/duration`。
  6. 完成态显示缩略图（GIF 回退原图；视频无封面显示 VIDEO 占位）、可点链接、复制链接、去管理；失败显示原因与「重试」按钮，登录过期额外提供 `/_auth/login`。
- 重试保留已有会话，不必从头重传；成功或 `400/413/415` 后清除会话。

## 管理 `/admin`（`assets/admin.js`）

- 顶部统计三格：作品数（图片/视频）、已用（剩余）、配额（含缩略图与封面说明），数据来自 `GET /api/admin/stats`。
- 表格：`GET /api/public/list` 分页（每页 48），列为缩略图 / 名称（含 `#id`）/ 类型 / 大小 / 时间 / 操作；每行 `role=listitem`，操作按钮带完整 `aria-label`。
  - 操作：复制链接（绝对 URL，sticky clipboard 降级）、打开原图（新标签）、删除。
  - 删除：点删除 → `#confirm` 弹窗二次确认（`role=dialog`、焦点限制在弹窗、Esc/背景取消、默认聚焦取消）→ `POST /api/admin/delete` → 用响应里的 `stats` 更新统计、移除该行、调整 offset/加载更多/空态；失败 toast。
  - 空态 `#admin-empty`；「继续加载」`#admin-more`；请求失败不会误显示空态。
  - 登录过期（`AuthError`）：显示 `#admin-notice` 内联提示与「重新登录」链接，并弹出错误 toast。
- 小于 860px 时隐藏类型/大小/时间三列，仅保留缩略图、名称、操作；420px 以下进一步收紧按钮与间距。

## 可访问性与响应式

- 顶部导航在 360px 宽度仍完整可见（不折叠进抽屉）；用户名称在 <430px 隐藏，<=370px 再收紧间距；窄屏不隐藏导航。
- 所有交互元素用 `<button>/<a>`，有 `:focus-visible` 2px 墨色轮廓（灯箱内为浅色轮廓）；导航当前页带 `aria-current=page`；缩略图 `alt=""` 由按钮 `aria-label` 描述，灯箱主图使用文件名。
- 上传区 `role=button tabindex=0`，支持 Enter/Space；拖拽有视觉高亮；队列区域 `aria-live=polite`。
- 灯箱与管理弹窗均为 `role=dialog aria-modal=true`，带 Tab 焦点循环与焦点归还；打开时禁止背景滚动。
- `@media (pointer: coarse)` 加大按钮/导航/品牌点击高度（≥34–44px）。
- `@media (prefers-reduced-motion: reduce)` 将过渡/动画时长降到 0.01ms；无无限动画。
- 禁止横向溢出：`body` 设 `overflow-x: hidden`，长文件名用 `text-overflow: ellipsis`，表格名称列与队列主体 `min-width: 0`。
- 底部 padding 使用 `env(safe-area-inset-bottom)` 适配触屏安全区。

## 视图与数据注入

- `lib/bootstrap.php` 的 `sz_render($view, $vars)`：注入 `pageTitle/active/user/scripts/bodyClass/status`，其余变量 `extract` 给视图；视图名限定小写字母并存在性检查，避免路径穿越。
- 受保护页面先 `sz_user()` 校验（含源站令牌），失败渲染 `forbidden`（HTTP 403）。
- 所有视图文件头部有 `defined('SHIZHEN')` 守卫，直接请求不会输出模板片段。
- `sz_asset($path)` 生成 `/assets/<file>?v=<mtime>` 缓存破坏；仅允许 `[A-Za-z0-9._-]` 文件名。
- 页面 HTML 中用户可控值只用 `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` 或由 JS `textContent` 注入。
