# pig-antigravity

[pi-antigravity v0.17.0](https://github.com/Rahularya01/pi-antigravity/releases/tag/v0.17.0) 的纯 PHP 移植版。它在 pig 中把 `antigravity` 注册为**模型 Provider**，但由未经修改的官方 Antigravity CLI（`agy acp`）运行 Agent 循环。pig 不使用 Google OAuth Token，也不请求 Antigravity 的内部接口。

[Antigravity 条款第 6 条](https://antigravity.google/terms/)允许第三方界面通过 ACP 接入未经修改的官方 Agent，但不允许在官方运行时之外复用 Antigravity 凭据，或把 Agent 当作裸模型代理。这不保证账号不被暂停。已被暂停的权限仍需向 Google 申诉。如果需要直接调用模型，请使用 Gemini API 或 Vertex AI。

## 要求与安装

- pig 2.0.68 或更新版本及其当前扩展 API。
- 在 `PATH` 中可找到[官方 Antigravity CLI](https://antigravity.google/docs/cli/acp/)。

```sh
pig install git:github.com/owner888/pig-antigravity
agy login
```

更新后重启 pig，或运行 `/reload`。`/login antigravity` 和 `/antigravity.acp login` 也会调用 `agy acp --login`。运行 `/antigravity.models` 或 `/antigravity.refresh`，再用 `/model antigravity/<模型 ID>` 选择模型。使用 `/thinking` 或模型选择器调整思考档位。即使 pig 里已有旧的 Antigravity 登录，也需要在官方 `agy` 中完成登录。

模型选择器显示的是 API 公开标价，不是 Antigravity 订阅的实际扣费。

本扩展注册的是 Provider；[`pig-agy`](https://github.com/owner888/pig-agy) 提供的则是接管整段 pig 会话的外部 Agent。一个会话选一种入口。Provider 会在多轮对话及工具调用之间保持同一个 ACP 会话，并在恢复时加载保存的 ACP 会话。加载失败时会停止并保留绑定；可重试，或明确运行 `/antigravity.acp reset` 新建会话。分支或换模型后如果必须创建新 ACP 会话，扩展会附带一段有长度限制的历史用户和助手文本，不会重放 pig 的系统提示词或工具结果。

ACP 通过按会话授权的本地 MCP 桥调用 pig 的活跃工具。工具由 pig 原生执行，包括参数校验、钩子和界面渲染。Antigravity 自带工具仍由 `agy` 执行；pig 在终端和网页对话中保留状态卡，不记录原始参数或输出。pig 自己执行的工具只显示原有卡片，不重复显示 ACP 通知。默认交互确认；无界面时拒绝，除非显式配置自动批准。已注册的 MCP 服务也会转给官方 Agent。

使用 pig 2.0.81 或更新版本时，确认删除本地 JSONL 会话，也会通过官方 CLI 删除明确关联的 Antigravity 会话。
pig 会话 ID 和本地文件的真实路径都必须匹配，因此删除分支副本或导入的副本不会删掉原会话。
即使 pig 本地文件进了废纸篓，官方会话也可能无法恢复。官方清理失败时会保留本地会话供重试。
v0.17.3 以前保存的绑定仍可续聊，但不会自动清理。

## 命令

在切换模型**之前**运行 `/handoff`，让当前模型写一份简短的 `handoff.md`。
核对笔记后用 `/model` 切到下一个模型，再让它读取文件。这是 pig 的提示模板，
不会自动切到 Antigravity 或转发历史。启动时加 `--no-prompt-templates` 可关闭本次运行的模板。

| 命令 | 用途 |
| --- | --- |
| `/antigravity.acp [status]` | 查看 ACP 状态、模型、思考档位、模式、会话及官方上报的上下文用量。 |
| `/antigravity.acp mode <default\|accept-edits\|auto\|plan>` | 切换 ACP 权限模式。 |
| `/antigravity.acp auto-approve <on\|off>` | 切换原生权限的自动批准，默认关闭。 |
| `/antigravity.acp commands` / `run /<命令> [参数]` | 列出官方命令和技能，或将命令发给已选中的 Antigravity Agent。 |
| `/antigravity.acp reset` / `login` | 忘记当前 ACP 会话绑定，或启动官方登录。 |
| `/antigravity.models` / `/antigravity.refresh` | 列出实际提供的模型和思考档位，或刷新并保存目录。 |
| `/antigravity.usage` | 通过 `agy usage` 查看额度，并显示当前 ACP 会话上报的上下文用量。pig 的 `/usage` 和网页用量面板仍只显示订阅额度。 |
| `/antigravity.credits [on\|off]` | 查看或显式更改官方 `~/.gemini/antigravity-cli/settings.json` 里的 `useG1Credits`。扩展不会自动启用。 |
| `/antigravity.search [--thinking] [--url <网址>] <查询>` | 通过官方 ACP 搜索，`--url` 可重复指定。 |
| `/antigravity.image [--ratio X:Y] [--path 文件] <提示词>` | 通过官方 ACP 生成图片，默认保存至项目内的 `.pig/generated-images/`。 |
| `/antigravity.fetch [--raw] <网址>` | 直接读取公开 HTTP(S) 页面，不调用模型或 Google 爬虫。 |
| `/antigravity.doctor` | 查看脱敏后的本地 ACP 诊断。 |

`google_search`、`generate_image` 和 `read_url_content` 是可选工具。搜索和生图命令共享一个限权、空闲时关闭的 ACP 辅助会话；其他 Provider 调用搜索和生图工具时也使用它。Antigravity 对话直接用 `agy` 自带的 `search_web` 和 `image-generator`，不再套一层辅助会话。`generate_image` 最多接收四张项目相对路径的参考图 `referenceImages`。网页读取器在每次跳转检查目标 IP，只连接已检查的地址，超长输出保存到私有临时文件。

## 配置

启动 pig 前设置以下环境变量。旧的 `NOAGY_` 前缀也可代替 `ANTIGRAVITY_`。

| 环境变量 | 默认值与作用 |
| --- | --- |
| `ANTIGRAVITY_ACP_BIN` | 先查 `PATH` 中的 `agy`，再查 `~/.local/bin/agy`；可覆盖程序位置。 |
| `ANTIGRAVITY_ACP_MODE` | 默认 `default`；也可选 `accept-edits`、`auto`、`plan`。 |
| `ANTIGRAVITY_ACP_AUTO_APPROVE` | 默认关闭。设为 `1` 自动批准原生权限。`ANTIGRAVITY_ACP_DANGEROUSLY_SKIP_PERMISSIONS` 是兼容别名。 |
| `ANTIGRAVITY_ACP_SANDBOX` | 默认关闭；设为 `1` 启用官方沙箱。限权辅助会话始终请求官方沙箱。 |
| `ANTIGRAVITY_ACP_ADD_DIRS` | 默认未设置；用系统路径分隔符分隔额外的工作区目录。 |
| `ANTIGRAVITY_NO_EXTRA_TOOLS` | 设为 `1` 禁用三个可选工具，不影响对应命令。 |
| `ANTIGRAVITY_NO_SEARCH_TOOL`、`ANTIGRAVITY_NO_IMAGE_TOOL`、`ANTIGRAVITY_NO_FETCH_TOOL` | 设为 `1` 禁用单个工具。 |
| `ANTIGRAVITY_DEFER_TOOLS` | 默认关闭；设为 `1` 可把三个可选工具登记为延迟加载。 |
| `ANTIGRAVITY_WEB_FETCH_MAX_CHARS` | 默认 `60000`；超过上限的完整输出保存到私有临时文件。 |

## 从直连旧版升级

先停止旧 pig 会话，并更新或停用其他仍直接使用 Antigravity OAuth 的扩展。用 `agy login` 重新登录。旧 `/antigravity.accounts`、账号迁移或轮换、每日 429 设置、OAuth 客户端和私有端点覆盖均未保留。账号、API Key 和 Enterprise 登录现在都在 `agy` 内管理。旧模型缓存不会使用。`pig-gemini-video` 的旧 Antigravity 路径依赖已停用的直连客户端，请改用该扩展的 Gemini API Key 路径。

## 验证

ACP 测试用合成子进程，不会使用官方登录：

```sh
PIG_DIR=../pig ../pig/vendor/bin/phpunit -c phpunit.xml --filter 'AcpTest|AntigravityExtensionTest'
```

[MIT](LICENSE)
