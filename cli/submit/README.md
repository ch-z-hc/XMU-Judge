# XMUOJ 命令行提交

支持 Windows x64、macOS（Apple Silicon / Intel）与 Linux，一行命令即可完成安装和 PATH 配置。

## 一行安装

### Windows（PowerShell 5.1 / 7）

```powershell
irm https://xmuxcpc.cn/tools/submit/install.ps1 | iex
```

无需管理员权限。脚本自动校验压缩包与可执行文件的 SHA-256，安装到 `%LOCALAPPDATA%\XMU-Submit\bin`，并加入当前用户的 `PATH`，当前窗口立即可用。

更新时重新运行同一条安装命令。也可手动下载 [Windows 安装包](https://xmuxcpc.cn/tools/submit/xmu-submit-windows-x64.zip)，解压后双击 `install.cmd`。卸载时先执行 `submit logout`，再双击解压目录中的 `uninstall.cmd`（或执行 `submit --uninstall-user`）。

### macOS 与 Linux（终端）

```sh
curl -fsSL https://xmuxcpc.cn/tools/submit/install.sh | sh
```

需要 Python 3.9 或更高版本（如 Linux 未预装 `curl`，可用 `wget -qO- https://xmuxcpc.cn/tools/submit/install.sh | sh`）。脚本自动校验安装包与程序的 SHA-256，安装到 `~/.local/bin/submit`，并将 `~/.local/bin` 写入当前 shell 配置文件（如 `~/.zshrc`、`~/.bashrc` 或 `config.fish`）。

卸载时先执行 `submit logout`，再运行：

```sh
curl -fsSL https://xmuxcpc.cn/tools/submit/install.sh | sh -s -- --uninstall
```

也可手动下载 `xmu-submit-unix.tar.gz`，解压后执行 `python3 xmu-submit-unix/install.py`（卸载加 `--uninstall`）。

## 提交

首次提交会提示登录 XMUOJ。输入密码时终端不显示字符。可先运行 `submit --dry-run a.cpp` 离线核对文件与目标，去掉 `--dry-run` 会真正提交。

| 场景 | 命令 |
| --- | --- |
| 自动识别当前正式赛或 VP 的 A 题（无需填比赛编号） | `submit a.cpp`（文件名非题号时用 `submit -p A sol.cpp`） |
| 用 GNU C++23 提交当前场次的 A 题 | `submit a.cpp -l cpp23` |
| 沿用旧题号补题 | `submit 13 a.cpp` 或 `submit 13.cpp`（或 `submit --practice -p 13 a.cpp`） |
| 用 GNU C++23 按旧题号补题 | `submit 13 a.cpp -l cpp23` |
| 离线核对目标、语言与文件大小 | `submit --dry-run a.cpp` |
| 指定正式赛的 A 题 | `submit --contest 18 a.cpp`（或 `submit --contest 18 -p A sol.cpp`） |
| 指定已开始的 VP 的 A 题 | `submit --vp 17 a.cpp`（或 `submit --vp 17 -p A sol.cpp`） |
| 绑定正式赛或 VP | `submit bind contest 18` 或 `submit bind vp 17` |
| 绑定后临时按旧题号补题 | `submit --practice -p 13 a.cpp` 或 `submit --practice 13.cpp` |
| 解除绑定 | `submit unbind` |
| 查看登录、绑定和最近的提交 | `submit status` |
| 离开电脑前退出 | `submit logout` |

示例中的 `18` 和 `17` 是比赛编号，`13` 是旧题号。题库按场次展示，补题可直接在原场用 **Submit** 提交。正式赛需要已报名且正在进行，VP 需要先在网页题库开始。拿到提交编号就想返回终端时加 `--no-wait`。网络中断后先查[评测记录](https://xmuxcpc.cn/submissions)，避免重复提交。

题号只能指定一次。例如 `submit -p B main.cpp` 和 `submit b.cpp` 都提交 B 题。从 1.1.1 或更早版本升级时保留有效登录，旧绑定自动解除。新版用 `submit bind` 手动绑定后，当前场次须与绑定一致，解除绑定用 `submit unbind`。若场次冲突或上传前参赛身份发生变化，程序会停止，请在网页核对后再试。

程序根据扩展名识别 C、C++、Java 和 Python 3。`.cpp` 默认使用 `cpp`，加 `-l cpp23`（或 `--lang cpp23`）可为本次提交选择 GNU C++23，具体以题目和比赛开放的语言为准。其他语言也可用 `-l` / `--lang` 指定语言编号，入口可用 `-e` / `--entry` 指定。源文件名用英文字母、数字、点、加减号和下划线，首字符用英文字母、数字或下划线。目录名可以包含中文，路径有空格时加双引号。

登录会话空闲 30 分钟或满 6 小时后需要重新登录。Windows 使用当前用户的 DPAPI，macOS 使用系统钥匙串（Keychain），Linux 使用内核密钥环。无法安全保留会话时可直接执行带题号或场次的提交命令，登录仅对当次操作有效。共用系统账号时务必执行 `submit logout` 再离开。

## 构建

在仓库的 `cli/submit` 目录，用 Windows x64 下的 64 位 Python 3.13 构建全部发行包。输出目录必须为空。

```powershell
py -3.13 -m venv ..\..\runtime\submit-build
..\..\runtime\submit-build\Scripts\python.exe -m pip install PyInstaller==6.22.3
..\..\runtime\submit-build\Scripts\python.exe -m unittest discover -s tests
..\..\runtime\submit-build\Scripts\python.exe packaging\build.py ..\..\runtime\submit-dist
..\..\runtime\submit-build\Scripts\python.exe packaging\build.py --verify ..\..\runtime\submit-dist
```

发布时将整个发行目录上传到站点外的空目录，在同一提交的 `cli/submit` 下执行 `python3 -B packaging/build.py --verify <待发布目录>`。通过后备份旧目录，整体切换 `/tools/submit/`，再从站点下载并核对 `SHA256SUMS.txt`、两份安装脚本及两份压缩包。Linux 和 macOS 可用 `python3 packaging/build.py --unix-only <空目录>` 构建本地测试包，单平台目录无法通过发布校验。
