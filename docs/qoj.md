# QOJ 自动造题

用本人的个人账号、评委或管理员账号打开「题库 → 添加题目 → 从 QOJ 导入」。填写 QOJ 题号、题目链接或已结束的比赛链接，点击「开始导入」。每次导入和重试都要先确认将本批题面和样例发给 OpenAI，使用本站 Codex 额度。一次最多 30 项，每人最多 60 项未完成任务。后台按发起人轮转。比赛无法展开时可直接粘贴一列公开题号。

展开「详情」可查看进度和测试统计。关闭网页不影响任务。正式比赛期间暂停领取新任务，推迟开赛时仍可领取。排队中或执行中的任务可取消。失败后可以重试，也可以上传题面重新导入。

新题存入个人题库。点「查看」进入题目，再点「验题」，即可看到标程、输入校验器、生成器及实际使用的参数、对拍正解和典型错解。旧缓存中仅靠输出文字判断合法性的校验器会留空，确认「开始验题」后由 AI 补齐。导入不会自动发起这次验题，绿勾沿用题库的完整验题要求。

重复导入会复用本人未改动的同一版本，保留已有草稿和验题结果。删除题目后，导入记录会标为「已删除」。再次导入会新建私有题，原比赛、提交和成绩保持不变。

## 在网页上验证 QOJ

公开题可以直接填写题号。需要登录时，在「从 QOJ 导入」页点击「在网页上验证」，无需在自己的设备上安装扩展。

1. 请确认隔离窗口地址栏为 `qoj.ac`。在官网亲自登录，完成网站要求的验证，回到 QOJ 首页。窗口限时 5 分钟，取消或断开后会销毁未完成的窗口。
2. 点击「完成验证」。核对首页的登录身份后关闭交互入口。「使用网页会话拉取题面」默认勾选。填写题号并提交后可以关闭本页，服务器会在同一浏览器中按需读取题面。
3. 会话最多保留 8 小时。网站要求重新登录、浏览器退出或服务重启时，使用该会话的任务会等待验证。用原账号重新验证后自动继续。匿名请求明确要求登录时，也会等到完成网页验证后再拉取。未获得访问权限或网站限流时请检查提示，稍后再试。
4. 在「账号设置」中点击「解除网页绑定」可立即关闭服务器浏览器并取消关联的未完成任务。更换账号前请先解绑。

只有发起验证的用户本人能在同一 XMU 会话中操作自己的窗口。连接使用短期单次票据和同一浏览器中的 HttpOnly 校验值，账号权限、XMU 登录会话、CSRF 和窗口编号均由服务端检查；比赛进行期间普通账号暂停使用隔离验证窗口。请勿分享窗口。浏览器只在服务器上的独立实例中运行，剪贴板关闭。服务器负责转发远程桌面和加密的网站连接，未设置输入、画面或网页内容日志。此方式不把 QOJ 密码和 Cookie 导出到 XMU 数据库或 Codex。请只导入有权交给 Codex 处理的公开题面与样例。

在「账号设置」取消勾选「使用网页会话拉取题面」即可匿名读取。已失败的匿名任务可点「用网页会话重试」。选择文件时优先使用文件。登录任务只走 QOJ，不查公共搜索缓存。请勿上传 Cookie、凭据或包含个人信息的整页存档。

## 题面与结果

- 只使用获准交给 Codex 处理的公开题面和样例。账号仅用于读取 QOJ 题面与题单，不读取原站隐藏数据，不向原站提交。登录信息、会话不交给 Codex。
- 匿名模式仅访问 `https://qoj.ac/` 的题号、比赛和对应题面文档。遇到限流或验证页面暂停直连至少 15 分钟。单题可由 Codex 根据公开搜索索引整理，必须匹配来源链接、题号和标题。来源可在造题进度中查看，导入的题面不附加来源链接或生成说明。索引可能过期，使用前请复核原题的约束和样例。
- 在线题页中匹配当前题号的 PDF 会在断网进程中逐页渲染，原件上限 8 MiB，最多 31 页，渲染图片合计上限 16 MiB。Codex 读取原页图片，按原语言转写题面、公式与样例，默认使用标准输入输出，题面省略旧式输入输出文件名和默认读写说明，保留具体格式要求。另一次独立会话逐页复核，同时对照文字层中可定位的上下标与成对样例。发现差异后自动修正并再核对一次。仍有疑义、缺页或依赖不可转写的图示时暂停导入。进度中可查看识别和复核阶段。
- 缺少完整题面时，选择「上传文件」上传单题静态 HTML 或 [JSON 示例](../extension/resources/qoj/example.json) 对应的 UTF-8 文件，最大 1 MB。请替换所有示例字段。时间单位为秒，内存单位为 MB。样例的输入和输出均为字符串。
- 题面转写、公开索引整理和分档复核会在提示中显式加载[造题规范](../extension/resources/qoj/AGENTS.md)。原文核对后，在造数和打包前统一整理整数界。绝对值至少为 $10^{5}$ 且有效数字不超过三位的简单整数界用十的幂或科学计数法，保留精确值。样例和测试数据保持原样。
- 按 ICPC 方式整理数据范围。核对原题后，去掉子任务分值、数据占比和测试点分组，保留完整的取值范围、条件限制、多组数据总量和答案保证。若约束仅列在分组表里，按各组允许输入的并集整理并独立复核。网页支持逐行读取的分档表，含合并单元格的表格或无法确认的范围会暂停导入。
- 支持答案唯一、标准输入输出、默认比较器的普通题，包括格式唯一的精确有限小数。测试点按全量约束生成，全部通过才算通过。交互、多解、特殊判题、浮点容差和依赖答案质量计分等题型需要另行处理。单文件和压缩包上限各为 8 MiB，解压后总计 32 MiB。空间不足时优先移除冗余测试点，保留极限点和识别错解的反例。
- 后台调用本机已登录的 Codex CLI，会消耗该账号额度。两次独立会话分别生成标程、造数器、错解和复核解、暴力解、输入校验器。所有程序在独立的本机沙箱内编译运行。检查公开样例、32 组小规模对拍、边界、随机、反例与极限数据。验证失败时最多自动修复两轮，单题处理上限 40 分钟。
- 用最终 ZIP 在隔离环境回放标程和错解，要求标程全过、错解能过样例但至少答错一个正式测试点。通过后调用 DOMjudge 导入，在同一事务核对题面、限制和各点内容，登记为发起人的私有题。相同题包会复用该作者已有且未改动的版本。正式评测机不接收验题提交。两份程序可能有相同的理解偏差，正式比赛使用前仍需复核并进行目标环境验题。

## 校内服务器安装

按[迁移步骤](../MIGRATION.md)备份数据库和 DOMserver，执行 `scripts/qoj.sql` 并部署扩展。先确认 systemd 支持下列服务的文件系统和系统调用隔离，安装 Python 3.10 以上、GNU C++17 编译器、GNU time、util-linux 和 Codex CLI。以服务账号 `xmu` 检查 `codex login status`。本机验证使用 Codex CLI 0.178.0。凭据只保存在该账号的登录环境中。

升级时同样需要执行 `scripts/qoj.sql`，以创建网页会话表和队列版本字段，保留原有任务。校内 Ubuntu 24.04 x86_64 使用 Python 3.12。在仓库根目录以 `xmu` 执行以下命令。升级已有运行目录时，先停止造题服务并备份旧目录。

```bash
install -d -m 0700 /var/lib/xmu-judge/qoj
stage=$(mktemp -d)
mkdir "$stage/pdf"
(cd "$stage" && apt-get download poppler-utils libpoppler134 liblcms2-2 libopenjp2-7 &&
  for pkg in *.deb; do dpkg-deb -x "$pkg" pdf; done)
sudo install -d -m 0755 /usr/local/lib/xmu-judge-qoj-pdf
sudo cp -R --no-preserve=ownership "$stage/pdf/usr" /usr/local/lib/xmu-judge-qoj-pdf/
sudo install -m 0644 scripts/qoj/render.py /usr/local/lib/xmu-judge-qoj-pdf/
sudo chmod -R a+rX /usr/local/lib/xmu-judge-qoj-pdf
rm -r -- "$stage"
test -x /usr/bin/time && test -x /usr/bin/prlimit || exit 1
sudo install -D -m 0644 scripts/qoj/sandbox.py /usr/local/libexec/xmu-judge-qoj-run.py
sudo install -m 0644 scripts/qoj/xmu-judge-qoj*.{service,socket} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable xmu-judge-qoj.service
sudo systemctl restart xmu-judge-qoj.service
systemctl is-active xmu-judge-qoj.service xmu-judge-qoj-{run,pdf}.socket
```

`xmu-judge-qoj.service` 随本站启动，按发起人轮转领取任务。在赛期间暂停领取新任务。进程重启后重新领取未完成的任务。更新工作进程代码后需重启此服务。沙箱套接字仅允许本机服务账号连接，每个程序使用一个临时用户，关闭网络，限制文件系统、内存、时间和进程数。不要直接在宿主机上执行生成的程序。

升级验题草稿交接功能时，确认已按迁移步骤安装 `problem_deleted.sql` 和 `build.sql` 中的表。空闲时停止造题进程，将扩展和 `scripts/qoj/sandbox.py` 配套更新后再启动。输入校验器以退出码 0 表示合法、1 表示非法，其他程序退出 1 仍会报运行错误。

任务和进度分别由 `xmu_qoj_job` 与 `xmu_qoj_worker` 保存。导入成功后清除任务中的补充文件，其他状态保留以供重试。经验证的题面、程序、种子和报告按用户保存在 `/var/lib/xmu-judge/qoj` 下，用户再次造题时清理其超过 30 天的记录。已导入的个人验题草稿单独保存在 `xmu_problem_build`，不随缓存清理。请按私有题库标准保护数据库、目录和备份，避免将其放入迁移包或网页目录。

旧版升级时先核对未完成任务。切换工作进程后，停止旧的 `xmu-judge-qoj-browser.socket`，移出对应的旧套接字和服务单元，执行 `sudo systemctl daemon-reload`。保留正在运行的网页会话服务。新版不读取旧密码绑定表和密钥，不会把旧版账号任务自动改为其他身份。若有旧任务待处理，完成网页验证后点击「用网页会话重试」。

升级旧版 PDF 提取器时，需同时部署 `scripts/qoj/render.py`、对应的 `xmu-judge-qoj-pdf@.service` 和扩展，执行 `sudo systemctl daemon-reload`。PDF 识别需要支持图片输入的 Codex 模型。

## 安装和维护隔离验证服务

完成上述依赖和数据库迁移后，以普通部署用户在仓库运行 `bash scripts/qoj/install-desktop.sh`。脚本为首次安装准备服务目录，在临时目录校验并解包 Playwright 驱动，仅用它下载配套的图形版 Chromium。登录由评委本人在原站操作。脚本按 Ubuntu 软件源的包索引安装独立的 TigerVNC、noVNC、WebSocket 和字体等运行文件。仅给专用浏览器路径授予使用用户命名空间的权限，保留浏览器自身沙箱。更新 Chromium 和依赖时，在停止会话服务且确认旧会话已结束后备份并移走原运行目录，再执行安装。

在承载 `xmuxcpc.cn` 和回环管理入口的 Nginx 同一 server 块中引入 `include /etc/xmu-judge/qoj-desktop.conf;`，校内环境将其单独一行放在已备份的 `/etc/xmu-judge/tls.conf` 末尾。重新部署 TLS 配置时保留这行。校验后重载。

```bash
sudo /var/lib/xmu-judge/lan/dist/usr/sbin/nginx -p /var/lib/xmu-judge/lan/ -c /var/lib/xmu-judge/lan/nginx.conf -t -e stderr
sudo systemctl reload xmu-judge-nginx
systemctl is-active xmu-judge-qoj-desktop.service xmu-judge-qoj-seat.socket
```

会话服务只监听本机 Unix 套接字，最多同时保留 3 个实例。每个实例有独立的动态用户、网络、桌面和临时目录。连接仅转发给 `qoj.ac` 和 `challenges.cloudflare.com` 的 HTTPS 端口。服务器中的读取组件只在 QOJ 首页运行，不读取登录表单。它核对身份，只接受题号或已结束的比赛编号。网页绑定表 `xmu_qoj_web` 保存版本、按版本计算的身份摘要、掩码和有效时间。会话文件随实例结束销毁。服务升级时同步安装 `scripts/qoj/{desktop.py,seat.py,fonts.conf}` 和 `extension/resources/qoj/connector/` 到 `/usr/local/lib/xmu-judge-qoj-desktop/` 的对应位置。按需更新 systemd 单元和 Nginx 片段。重启会话服务会结束所有网页会话。

回退前停止新验证和造题，核对使用网页会话的未完成任务。旧版本不能处理以 `w` 开头的绑定版本或 `waiting` 任务。保留新表和任务记录。恢复备份的应用和 Nginx 配置并重载 PHP 和 Nginx，再停用 `xmu-judge-qoj-desktop.service` 与 `xmu-judge-qoj-seat.socket`。确认原有任务可正常处理后恢复造题。

## 验证与回退

`python3 -B tests/qoj.py` 离线验证解析、筛选、打包和拒绝路径；`sudo -u xmudb /etc/xmu-judge/cli php -- /var/lib/xmu-judge/domserver/webapp < tests/qoj_access.php` 使用连接内临时表验证各角色权限、跨用户任务隔离、赛中限制与轮转调度。写入测试请在隔离实例中使用专用库、`XMU_QOJ_STORE` 和 `XMU_QOJ_SOCKET`。线上只读检查服务状态、心跳、页面和资源。

需暂停时执行 `sudo systemctl stop xmu-judge-qoj.service`。回退前确认没有待处理的登录任务，防止旧版本按匿名模式执行。停止 `xmu-judge-qoj-{run,pdf}.socket`，确认无活动进程，再恢复更新前的服务单元、扩展和 PHP 缓存并重载 PHP。保留新增表、私有目录和已导入的题目，避免覆盖上线后的账号、比赛、成绩或提交。
