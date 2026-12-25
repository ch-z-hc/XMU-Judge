# XMUOJ 命令行提交

在 Windows x64 的 PowerShell 5.1 或 7 中执行以下命令。

```powershell
irm https://xmuxcpc.cn/tools/submit/install.ps1 | iex
```

安装后在当前窗口的代码目录中执行 `submit 13 a.cpp`。脚本会校验 ZIP 和程序的 SHA-256，只为当前用户安装，无需管理员权限。如果已有其他同名命令，安装程序会停止。

## Windows x64

也可从[校内下载页](https://xmuxcpc.cn/tools/submit/index.html)手动下载 ZIP，解压后双击 `install.cmd`。手动安装后重新打开终端，在代码目录中执行以下命令。

```shell
submit 13 a.cpp
```

安装包自带运行环境。它把程序放在 `%LOCALAPPDATA%\XMU-Submit\bin`，将这个目录加入当前用户的 PATH。卸载时先执行 `submit logout`，再双击解压目录中的 `uninstall.cmd`。重新打开终端后生效。

## Linux

需要 Python 3.9 或更高版本。在下载目录执行以下命令。

```sh
tar -xzf xmu-submit-linux.tar.gz
python3 xmu-submit-linux/install.py
export PATH="$HOME/.local/bin:$PATH"
```

程序安装到 `~/.local/bin/submit`，安装器不修改 shell 启动文件。若新终端找不到命令，重新执行上面的 `export`。请在同一终端使用。卸载时先执行 `submit logout`，再从下载目录执行 `python3 xmu-submit-linux/install.py --uninstall`。

## 提交

首次提交会提示登录 XMUOJ。输入密码时终端不显示字符。可先运行 `submit --dry-run 13 a.cpp` 离线核对文件与目标。去掉 `--dry-run` 会真正提交。

| 场景 | 命令 |
| --- | --- |
| 题库第 13 题 | `submit --practice -p 13 a.cpp` 或 `submit 13 a.cpp` |
| 用 GNU C++23 提交题库第 13 题 | `submit --practice -p 13 a.cpp -l cpp23` |
| 从文件名推断题号 | `submit 13.cpp` |
| 自动识别当前正式赛或 VP 的 A 题 | `submit -p A a.cpp` |
| 指定正式赛的 A 题 | `submit --contest 18 -p A a.cpp` |
| 指定已开始的 VP 的 A 题 | `submit --vp 17 -p A a.cpp` |
| 绑定正式赛或 VP | `submit bind contest 18` 或 `submit bind vp 17` |
| 绑定后提交 A 题 | `submit A a.cpp` 或 `submit a.cpp` |
| 绑定后用 GNU C++23 提交 A 题 | `submit a.cpp -l cpp23` |
| 绑定后临时提交题库 | `submit --practice -p 13 a.cpp` |
| 解除绑定 | `submit unbind` |
| 查看登录、绑定和最近的提交 | `submit status` |
| 离开电脑前退出 | `submit logout` |

示例中的 `18` 和 `17` 请替换成实际比赛编号。正式赛需要已报名且正在进行，VP 需要先在网页开始。拿到提交编号就想返回终端时加 `--no-wait`。网络中断后先查[评测记录](https://xmuxcpc.cn/submissions)，避免重复提交。

程序根据扩展名识别 C、C++、Java 和 Python 3。`.cpp` 默认使用 `cpp`，加 `--lang cpp23` 可为本次提交选择 GNU C++23，具体以题目和比赛开放的语言为准。其他语言也可用 `--lang` 指定语言编号，入口可用 `--entry` 指定。源文件名用英文字母、数字、点、加减号和下划线，首字符用英文字母、数字或下划线。目录名可以包含中文，路径有空格时加双引号。

登录会话空闲 30 分钟或满 6 小时后需要重新登录。Windows 使用当前用户的 DPAPI，Linux 使用内核密钥环。无法安全保留会话时可直接执行带题号或场次的提交命令，登录仅对当次操作有效。共用系统账号时务必执行 `submit logout` 再离开。

## 构建

在仓库的 `cli/submit` 目录，用 Windows x64 下的 64 位 Python 3.13 构建两套发行包。输出目录必须为空。

```powershell
py -3.13 -m venv ..\..\runtime\submit-build
..\..\runtime\submit-build\Scripts\python.exe -m pip install PyInstaller==6.22.3
..\..\runtime\submit-build\Scripts\python.exe -m unittest discover -s tests
..\..\runtime\submit-build\Scripts\python.exe packaging\build.py ..\..\runtime\submit-dist
```

只发布生成的 `index.html`、`install.ps1`、`SHA256SUMS.txt` 和两个压缩包。安装脚本中的校验值来自同一批 Windows 发行包。Windows 可用 `Get-FileHash`，Linux 可用 `sha256sum` 核对下载页提供的 SHA-256。
