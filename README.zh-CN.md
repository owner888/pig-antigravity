# pig-antigravity

给 [pig](https://github.com/owner888/pig) 编程智能体用的 Google Antigravity：用 Antigravity 订阅跑 Gemini、Claude 和 GPT-OSS，不走按量计费的 API key。它是 [pi-antigravity](https://github.com/Rahularya01/pi-antigravity) 的 PHP 移植，跟随其版本同步（当前 0.15.0）。

[English](README.md)

## 安装

```bash
pig install git:github.com/owner888/pig-antigravity
```

没有 Composer 依赖。本工作区需要 pig 2.0.67 之后的上游注册选项 API 及其核心 OAuth 多账号管理（`Provider::managedAccounts`）。旧账号文件保留供显式迁移，不再作为第二套运行中的凭据存储。

## 使用前须知

这不是 Google 官方集成。请求按 Antigravity CLI 的方式发往 Google 的 Code Assist 后端，Google 可能因此限制或停用以这种方式使用订阅的账号。请用你承受得起失去访问权的账号。

> [!WARNING]
> Google Antigravity 附加服务条款第 6 节禁止用第三方软件访问面向个人用户的 Antigravity OAuth 端点，Google 已因此暂停或停用过一些个人账号（[pi-antigravity#154](https://github.com/Rahularya01/pi-antigravity/issues/154)）。如果你的账号必须保持合规，请使用官方的 `agy` CLI 或已授权的 Gemini Enterprise。

登录默认使用 Google 公开的 Antigravity 桌面 OAuth 客户端，与 pi-antigravity 相同，无需事先配置。要用自己的客户端，在环境变量里同时设置 `ANTIGRAVITY_CLIENT_ID` 和 `ANTIGRAVITY_CLIENT_SECRET`，或在 pig 的 `settings.json` 里同时设置 `antigravity.clientId` 和 `antigravity.clientSecret`。

## 登录

```
/login antigravity
```

浏览器打开后回到 `localhost:51121/oauth-callback`。然后选模型：

```bash
pig --model antigravity/gemini-3.8-flash
```

显式登录另一个已授权账号时，原账号保留在 pig 核心账号存储中。通过 pig 统一的终端 `/accounts` 选择器或 Web「模型账号」面板选择、移除指定账号。删除当前账号不会自动选中其他账号。遇到限额或认证拒绝会报告错误，不在请求中自动切换账号。

### 迁移已有账号存储

先停止其他会话及旧账号扩展，再在空闲会话执行 `/antigravity.accounts migrate`，随后打开 `/accounts`。该操作一次性导入已识别的非当前账号，保留当前 `auth.json` 凭据和已有更新记录，原文件作为备份不被修改。旧当前凭据可补充确认的账号身份，不替换 Token；存在歧义则拒绝导入。没有当前凭据时须显式选择账号。迁移后不要让旧扩展继续操作该备份。

每个账号每天（按本地时间）最多被 429 拒绝 5 次；达到之后，当天不再用这个账号发出任何请求，这一轮会以一条提示结束，提示不会发给模型。次数在 pig 自己的 `~/.pig/agent/settings.json` 里设置：

```json
{ "antigravity": { "daily429Limit": 5 } }
```

## 它带来什么

| | |
| --- | --- |
| **`antigravity` provider** | 后端对你的账号公布的模型，在会话开始时询问，最多每四小时一次，存在 `~/.pig/agent/models-store.json`。thinking 等级决定实际发出的运行时模型（`gemini-3.8-flash` 在 medium 下发的是 `gemini-3.8-flash-medium`） |
| **图片模型** | `gemini-3.1-flash-image` 及其回退模型，走 pig 的 `generateImages` |
| **`generate_image` 工具** | 生成图片，保存到 `.pig/generated-images/`，或工作目录内的指定路径。`referenceImages` 可随提示词附上最多四张项目内的 PNG、JPEG、WebP 或 GIF 参考图（每张不超过 10 MB） |
| **`google_search` 工具** | 通过已登录账号做 Google Search grounding：一份带来源的简短证据摘要 |
| **`read_url_content` 工具** | 通过 Google 的爬虫读取一个公开网页，交给模型的是 Markdown：去掉导航的正文，附带来源、这份副本是否完整、是否像登录墙或空的应用外壳。不执行 JavaScript，不读 PDF，拒绝内网和本机地址，长页面另存为私有临时文件。需要 PHP 的 `dom` 扩展（`apt install php-xml`、`dnf install php-xml`；Homebrew 和官方 Docker 镜像的 PHP 自带），缺少时会提示安装 |
| **模型账号** | pig 统一的终端 `/accounts` 选择器与 Web「模型账号」面板管理账号、显示当前使用状态和有效期。限额进度条在 pig 的「用量」面板 |

### 命令

| 命令 | |
| --- | --- |
| `/antigravity.usage` | 各限额池的剩余量和重置时间（pig 的 `/usage` 和 web「用量」面板里也有） |
| `/antigravity.models [all]` | 当前目录里的模型 |
| `/antigravity.accounts migrate` | 显式导入旧存储；通过核心 `/accounts` 管理账号 |
| `/antigravity.refresh` | 立即向后端询问模型目录 |
| `/antigravity.credits [on\|off]` | 账号的 Google One AI 额度余额，以及限额池用完后请求是否可以动用它。默认关闭，用户空闲时显式输入命令切换，保存到扩展自己的 `~/.pig/agent/antigravity-credits.json` 的 `useG1Credits` |
| `/antigravity.search [--thinking] [--url <url>] <query>` | Google Search grounding |
| `/antigravity.fetch [--raw] [--path <file>] <url>` | 像 `read_url_content` 那样读取一个网页；`--raw` 显示爬虫返回的原文，不做转换；`--path` 把整页写到工作目录内的文件里，不在界面上显示 |
| `/antigravity.image [--ratio <w:h>] [--model <id>] [--path <file>] <prompt>` | 生成图片 |
| `/antigravity.doctor` | 去掉敏感信息的诊断输出 |

额度偏好从磁盘读取并立即生效。优先级为现有环境变量覆盖、扩展自己的偏好、旧版用户 `settings.json` 额度字段、官方 CLI 设置。扩展偏好文件格式无效时关闭。项目设置不能打开额度消耗。显式用户命令仍会同步已存在且格式有效的官方 CLI 设置文件，但不再改写 pig 核心设置文件。

### 环境变量

| 变量 | |
| --- | --- |
| `ANTIGRAVITY_CLIENT_ID`、`ANTIGRAVITY_CLIENT_SECRET` | 用自己的 OAuth 客户端替代内置的（见上） |
| `ANTIGRAVITY_PROJECT_ID` | Google 没有给出 Cloud 项目时，登录所用的项目 id；不设则由账号邮箱推算出一个 |
| `ANTIGRAVITY_USER_AGENT` | 替换请求携带的 Antigravity CLI `User-Agent`。后端只对较新的 CLI 版本展示较新的模型 |
| `ANTIGRAVITY_BASE_URL` | 只向这一个 `https://*.googleapis.com` 端点询问目录，而不是默认的两个 |
| `ANTIGRAVITY_CATALOG_REFRESH_INTERVAL_MS` | 已保存的目录复用多久（默认四小时；`0` 表示每次都问） |
| `ANTIGRAVITY_NO_EXTRA_TOOLS`、`ANTIGRAVITY_NO_SEARCH_TOOL`、`ANTIGRAVITY_NO_FETCH_TOOL`、`ANTIGRAVITY_NO_IMAGE_TOOL` | 设为 `1` 时不注册对应工具；provider 和斜杠命令保留 |
| `ANTIGRAVITY_WEB_FETCH_MAX_CHARS` | `read_url_content` 返回页面的多少个字符（默认 60000）；其余在另存的文件里 |
| `ANTIGRAVITY_INLINE_SYSTEM` | 系统提示词放在哪里。部分面向个人用户的端点遇到超过 126 个字符的 `systemInstruction` 会回一个通用的 429，而同样的文字放进对话里多长都接受，所以默认把较长的提示词移进第一条用户消息。`1`/`true`/`on` 总是移进去，`0`/`false`/`off`（或 `ANTIGRAVITY_PROMPT_GUARD=off`）从不移 |
| `ANTIGRAVITY_USE_CREDITS` | `1`/`0` 打开或关闭 Google One AI 额度超量，优先于设置文件 |
| `ANTIGRAVITY_LOCATION`、`ANTIGRAVITY_ENTERPRISE_PROJECT`、`ANTIGRAVITY_USER_TIER` | Gemini Enterprise：`eu` 或 `us`（或用 `ANTIGRAVITY_ENTERPRISE=1` 表示 `global`）时，对话只发往该地区的 Business AI Code 主机，并带上许可证的 Cloud 项目 id 和等级。不会回退到普通端点，开启期间拒绝生成图片 |
| `PIG_OFFLINE` | 设置后不再通过网络询问目录 |

## 文件

当前登录仍保存在 pig 实际使用的 `auth.json`；旁边的 `auth.json.accounts.json` 存核心管理的非当前账号。`antigravity-accounts.json` 仅作为旧账号导入来源，本扩展不再写入；请自行妥善保留或安全处置备份。`models-store.json` 存模型目录。pig 自己没有目录时，会读 pi 写的那份（`~/.pi/agent/models-store.json`）。

## 开发

测试对着一份 pig 检出运行：

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` 默认是本包旁边的 `pig` 目录。`scripts/fetch-antigravity-models.php` 根据线上目录打印内置的回退表（需要已登录的账号，或用 `--from <保存的响应>`）。

## 许可

MIT，见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。
