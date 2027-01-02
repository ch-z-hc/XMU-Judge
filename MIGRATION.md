# XMU Judge 迁移

迁移包适用于全新、专用的 [DOMjudge 9.0.2](https://www.domjudge.org/download) 实例，也可用于更新已安装 XMU 扩展的同版本专用实例。包内有 XMU 扩展、题库、初始化脚本和积分测试，不含预览账号密码、管理员密钥、提交代码或历史比赛。

仓库自带的 10 道题用于演示，`fixtures/problems.json` 和题包中的全部测试及答案均已公开。正式比赛请另备题目和数据，将题包、备份和密钥存放在网站公开目录之外。

## 打包迁移

从源码生成迁移包时，在仓库根目录运行 `python3 scripts/package.py`，Windows 可使用 `py -3 scripts/package.py`。脚本读取当前工作区并校验必需文件，默认生成 `XMU-Judge-transfer.zip`。如文件已存在，请另指定输出名，例如 `python3 scripts/package.py transfer-2.zip`。

迁移包不含 Windows 预览启动脚本和 `cli/submit/`。站内指南中的命令行工具从 `https://xmuxcpc.cn/tools/submit/` 下载。需要发布工具时，请按源码仓库中 `cli/submit/README.md` 的「构建」一节单独打包和校验。

## 安装或更新扩展

**先备份目标数据库和 DOMserver 目录。** 新实例请按[官方 DOMserver 文档](https://www.domjudge.org/docs/manual/9.0/install-domserver.html)安装并初始化默认角色和语言。已有其他比赛且只需题库时，请直接看[单独导入试题](#单独导入试题)。

解压迁移包，进入 `XMU-Judge` 目录。请确认 Web 端 PHP 的 GD 扩展支持 JPEG、PNG 和 WebP，`upload_max_filesize` 至少为 8 MB，`post_max_size` 和 Web 服务器的请求体上限应大于 32 MB。用有建表和更新配置权限的数据库账号执行以下脚本，请使用实际的数据库用户名和库名。

```bash
mariadb -u xmu_admin -p domjudge < scripts/rating.sql
mariadb -u xmu_admin -p domjudge < scripts/flags.sql
mariadb -u xmu_admin -p domjudge < scripts/feedback.sql
mariadb -u xmu_admin -p domjudge < scripts/members.sql
mariadb -u xmu_admin -p domjudge < scripts/email.sql
mariadb -u xmu_admin -p domjudge < scripts/sessions.sql
mariadb -u xmu_admin -p domjudge < scripts/awards.sql
mariadb -u xmu_admin -p domjudge < scripts/practice.sql
mariadb -u xmu_admin -p domjudge < scripts/contest_registration.sql
mariadb -u xmu_admin -p domjudge < scripts/virtual_participation.sql
mariadb -u xmu_admin -p domjudge < scripts/authors.sql
mariadb -u xmu_admin -p domjudge < scripts/problem_deleted.sql
mariadb -u xmu_admin -p domjudge < scripts/build.sql
mariadb -u xmu_admin -p domjudge < scripts/private_submission.sql
mariadb -u xmu_admin -p domjudge < scripts/assist.sql
mariadb -u xmu_admin -p domjudge < scripts/qoj.sql
mariadb -u xmu_admin -p domjudge < scripts/srk_vp.sql
mariadb -u xmu_admin -p domjudge < scripts/divisions.sql
mariadb -u xmu_admin -p domjudge < scripts/display.sql
```

`srk_vp.sql` 创建校内赛制表 `xmu_contest_format`（支持 ICPC / CCPC 赛制）。

`contest_registration.sql` 创建比赛报名表 `xmu_contest_registration`。迁移时保留已有报名记录，并核对比赛和参赛者的对应关系。

`virtual_participation.sql` 同时创建虚拟参赛与历史赛果表。已有实例也需执行。迁移带外站回放的个人赛时，一起备份 `xmu_history_player`、`xmu_history_submission` 和 `xmu_history_detail`，按目标比赛和题目映射 `cid`、`probid`。保留原站提交编号、相对秒数及通过后的提交。重评前备份原判，核对代码和题包，在独立队列按本站配置评测。按题库顺序保存测试点记录，以 `input` 存输入文件名。核对结果后在同一事务中更新判定和详情，评测列表、原榜与虚拟参赛共用这一份结果。学号仅用来匹配个人资料，未匹配时榜单只展示末 4 位。备份和导入文件不得放入仓库或公开目录。

历史回放按原始秒数计分和排序，榜单沿用站内分钟显示。错一次加 20 分钟，编译错误也计入尝试。虚拟参赛按已过时间显示，封榜后其他人的新提交显示为待定，比赛结束解冻。校验时对照原榜的通过数、罚时、首解、逐题尝试数，以及封榜前后和结束时的榜单。回放数据独立于评测队列、正式提交和积分。

已导入详情的历史提交会按原提交时间列入「评测」（`/submissions`）。列表、榜单和详情都用 `#原提交编号`，详情链接保留 `history` 参数。导入前检查各场原提交号互不重复，并与本站已有编号错开。两届校赛原提交号最大为 `1868`，本站新提交从 `1869` 或更高的自增值开始。完整学号匹配到启用的个人账号后，记录会显示站内用户名并归入「我的提交」，其余只显示学号末 4 位。列表和详情沿用赛后源码的访问限制。同一场的补题列表仍只显示本站补题。

可选的赛后源码详情按 `(cid, source_id)` 关联原提交。只导入已获准赛后查看的源码和编译信息纯文本。`tests` 为按原顺序排列的测试点数组，每项记录 `verdict`（如 `AC`）、`time`（毫秒）和 `memory`（KiB），不含测试输入和答案。用原站文件大小校验源码，检查学号等个人信息。登录后从赛后榜单的题格查看，正式比赛期间限制普通用户访问，本场虚拟参赛进行中也禁止直接读取。

`feedback.sql` 新建反馈、消息和图片表。反馈按登录账号保存，只有本人和管理员能查看，删除账号会级联删除该账号发起的反馈。备份中含有反馈内容和截图，请限制访问权限。每条消息最多附 4 张图片，每张不超过 8 MB。升级后用测试账号从首页进入「Bug 反馈」，粘贴截图并按回车发送，再用管理员账号从评委后台进入「Bug 反馈」回复。换一个浏览器登录原账号，检查新回复和图片。

`divisions.sql` 将旧版个人组及系统预设的个人训练赛后缀更新为 Individual。组别 ID `xmu-solo`、个人积分榜地址和 `--type=solo` 参数保持不变。自定义比赛名称不变。

新表 `xmu_rated_contest` 只记录赛前选定的比赛及选定时间，通过外键关联 `contest` 表。删除比赛时对应记录一并删除。已经开赛的比赛不会补计积分。

`xmu_team_image` 按 `teamid` 保存 96 × 72 的 PNG 缩略图。比赛榜单、赛季积分榜和资料页共用同一张图片。未上传时显示本地默认头像。登录后从右上角账号菜单打开「修改资料」，在「榜单图片」中更换图片或恢复默认。旧版的国家代码不再读取，已有学校资料保留在后台。

`members.sql` 创建或升级个人资料表 `xmu_person`、名单表 `xmu_roster` 和邀请表 `xmu_team_invite`。旧版也要执行，需有 ALTER 权限。学号唯一并保留前导零，年级按入学年份保存。老账号的年级可为空，下一次保存资料时再填写。账号与队伍联合唯一，席位 1 是队长，2 和 3 是队员。后台变更名单会撤回原队长发出的待确认邀请。删除账号会移除其资料、名单绑定和关联邀请。请限制数据库及备份的访问权限。

更新赛季奖项功能前执行 `awards.sql`。旧版升级需要 ALTER 权限，原有手动关联保留。表 `xmu_season_award` 只保存管理员对赛站、队名和参赛姓名的决定。指定个人账号 ID 表示手动确认，`userid` 为空表示不关联。改回「自动匹配」时清除这条决定。每个账号在同一站只占一个席位，删除账号时关联随之删除。

系统读取成绩时按 `xmu_person.full_name` 与当站参赛姓名精确匹配，不写入自动结果。仅限独立、启用、可公开展示且只有选手角色的个人账号。出现重名时暂停自动关联，改名后重新匹配。人工指定的账号不随姓名变动。更正 `extension/resources/seasons.json` 中的队名或参赛姓名前，先在「人员 → 赛季奖项」清除相应的人工决定，更新快照后再核对。

`authors.sql` 建立 `xmu_contest_author` 和 `xmu_problem_author`，记录比赛的创建者、首次发布时间和私有题归属。「我的题库」只列本人未组入比赛的私题。管理员在「比赛 → 新建比赛」选题。移出最后一场比赛后，题目归还原作者。上传限制为 8 MB。反向代理和 PHP 的请求体限制应为 multipart 表单预留空间。

`problem_deleted.sql` 建立题库移除标记表 `xmu_problem_deleted`。旧站先验证受限备份，待比赛和队列空闲后建表，再部署扩展。脚本可重复执行。移除已关联比赛的题目时保留比赛、提交和成绩。回退请保留标记表和全部记录，旧版会重新显示已移除的题目。

`build.sql` 建立私有验题表 `xmu_problem_build`。**旧库的 `package` 仍为 `MEDIUMBLOB` 时，即使以前执行过脚本也要重跑。** 先限制备份访问权限并验证数据库和 DOMserver 备份。待无比赛、验题或 AI 任务时，用具备 ALTER 权限的账号执行。脚本只将该列扩为 `LONGBLOB`，可重复执行。核对升级前后的记录数和草稿、报告、包的 SHA-256，再部署扩展。回退应用时保留宽列，避免截断新包。

MariaDB 的 `max_allowed_packet` 至少设为 128 MiB。校内机同步用 `scripts/backup-db.sh` 更新 `/usr/local/sbin/xmu-judge-backup`，保留原属主和执行权限。导出与恢复客户端均加 `--max-allowed-packet=128M`，为增量包、同一行的草稿和报告及 SQL 转义留足空间。核对压缩包校验和后，在独立库试恢复，例如 `gzip -dc backup.sql.gz | mariadb --max-allowed-packet=128M -u xmu_admin -p domjudge_restore`。再次核对表结构、行数和摘要。备份中的代码与测试数据仅限维护人员访问。

`private_submission.sql` 创建私有题的个人提交表 `xmu_private_submission`，可重复执行。旧站升级前先验证受限备份，确认比赛和队列空闲，再建表、部署扩展并重启 `xmu-judge-build`。提交源码和结果仅供本人查看，删除题目或账号时一并删除。备份须限制访问。回退前等私有提交处理完，保留新表与已有记录。

`assist.sql` 创建 AI 检查任务表 `xmu_problem_assist` 与用户接口配置表 `xmu_assist_config`，可重复执行，须在部署前一并执行。按[题库验题](docs/problem-building.md)安装校验过的 testlib、独立运行套接字和后台进程。

`qoj.sql` 建立自动造题队列和服务心跳表。部署扩展后，按 [QOJ 自动造题](docs/qoj.md) 安装本机沙箱和后台服务，核对 Codex 登录状态。未启动后台服务时，排队任务保留在数据库中。

使用该题的所有启用比赛结束并解冻后，登录用户可从符合条件的提交详情逐个下载公开测试点。普通选手只能预览自己提交的程序输出。正式比赛进行期间，或本人、所在队伍正在虚拟参赛且该场包含这道题时，普通选手暂时无法查看或下载对应数据。完整 ZIP 仅限管理员和有该题管理权限的作者下载。正式比赛请使用独立的未公开数据。

`display.sql` 会隐藏学校名称和校徽，关闭 DOMjudge 原生赛时提交详情中的样例运行反馈，仅在编译失败时提供编译日志。题面样例不受影响。首次安装或从旧版升级时执行一次即可。之后如需保留自定义显示设置，跳过此脚本。

**Submissions** 中本人或本队提交的源码预览、复制和下载共用 DOMjudge 的 `allow_team_submission_download` 设置，包括历史提交和待判提交。`display.sql` 在该项尚未配置时将其开启，保留管理员已有的选择。可在 Jury 中关闭。

再用有部署目录写权限的维护账号、DOMserver 对应的 PHP CLI 和 Composer 2 安装扩展。将下列路径替换为实际路径。脚本会复制扩展、更新 Composer 类映射并清理 Symfony 缓存。

```bash
WEBAPP=/opt/domjudge/domserver/webapp
ARCHIVE=/opt/src/domjudge-9.0.2.tar.gz
bash scripts/extension.sh "$WEBAPP" "$ARCHIVE"
php tests/rating.php
php tests/awards.php
php tests/images.php "$WEBAPP"
```

首页使用根路径 `/`，比赛列表保留在 `/contests`。比赛、题库、评测、积分榜及相关下载和数据接口均需登录。匿名访问页面会跳到登录页，相关 API 返回 HTTP 401。请用首页检查站点是否就绪。升级已有实例时，若 Nginx 仍将根路径重定向至比赛列表，请参考 `scripts/lan-nginx.conf` 的 `location = /`，让根路径交由 DOMserver 处理。保留本机的监听配置和 FastCGI 参数，验证配置后再重载。

导航扩展通过 `config/packages/xmu_navigation.yaml` 加载公开页和参赛页的菜单，原生菜单文件保留。升级脚本仅清理与已发布版本内容一致的旧扩展文件。登录后可从右上角账号菜单进入「修改资料」，在「比赛」选择比赛或打开「积分榜」。点击比赛名进入 **Problemset**，通过 **Home** 查看提交，通过 **Scoreboard** 查看赛时榜单。

安装时，`scripts/branding.php` 和 `scripts/jury.php` 从原版 9.0.2 模板生成 `templates/xmu/` 下的 XMU Judge 模板，保留上游模板。普通页面与独立题面共用终端图标 `public/images/xmu-icon.svg` 和 `public/favicon.ico`。若部署在子路径，请同时检查域名根目录的 `/favicon.ico`。

**已有 XMU 专用实例请跳过初始化。** 升级后，已启用的 Team 登录账号恢复提交权限。上线前请核对 **人员 → 登录账号** 中的队伍账号，收回不用的登录权限。曾经共享过的密码应当重新设置。没有登录账号的队伍可在队伍详情中点击 **添加账号** 补建。原有名单、提交和成绩保留。

## 初始化新实例

仅在全新专用实例上执行。初始化脚本会设置全局罚时、源文件大小和内存限制，并停用 DOMjudge 自带的 Demo contest。以下两种方式任选一种。

**只导入参赛类型和题库，稍后在后台建赛**

```bash
php fixtures/seed.php --webapp "$WEBAPP"
```

**导入题库并用全部 10 道题创建一场积分赛**

```bash
php fixtures/seed.php --webapp "$WEBAPP" --type=team --start='2027-03-01 13:00:00' --rated
```

使用 `--rated` 时必须同时指定 `--type` 和 `--start`，不能与 `--preview` 共用。请按北京时间填写未来的开赛时间。团队赛用 `--type=team`，个人赛用 `--type=solo`。普通训练赛省略 `--rated`。指定 `--type` 但省略 `--start` 时，脚本把开赛时间设为 10 分钟前。

默认赛长 5 小时，最后 1 小时封榜，比赛结束时解冻。只有最终通过的题目才计罚时。首次通过前，每次计罚的错误提交增加 20 分钟，编译错误不计罚时。

## 校园网站点的 HTTPS

[校内入口](https://xmuxcpc.cn/)使用 Nginx 和 Let's Encrypt。校园网限制公网入站，当前通过 Certbot 手动验证 DNS。**续签需要更新 TXT 记录**，仅开启 `certbot.timer` 无法完成验证。到期前一个月在服务器执行以下命令。

```bash
sudo certbot certonly --manual --preferred-challenges dns --cert-name xmuxcpc.cn -d xmuxcpc.cn \
    --deploy-hook /etc/letsencrypt/renewal-hooks/deploy/xmu-judge
```

在域名解析中添加本次命令要求的 TXT 记录。按提示核对 `_acme-challenge` 的新值，生效后回车。签发成功后可以删除本次记录。部署钩子会核验证书、更新 Nginx 读取的文件并重载服务。用以下命令确认线上证书和旧入口跳转。

```bash
for family in -4 -6; do
    openssl s_client "$family" -connect xmuxcpc.cn:443 -servername xmuxcpc.cn -verify_hostname xmuxcpc.cn -verify_return_error </dev/null | openssl x509 -noout -dates
    curl "$family" -fsSI 'http://xmuxcpc.cn:8080/register?from=test'
    curl "$family" -fsSI https://xmuxcpc.cn/register
done
```

恢复本机配置时，先备份 `/var/lib/xmu-judge/lan/nginx.conf` 和 `/etc/xmu-judge`，核对在赛情况。以下配置仅适用于 `xmuxcpc.cn` 的 systemd 服务，开发预览保持原样。

1. 创建专用系统组 `xmu-judge-tls`，将 [credentials.conf](scripts/https/credentials.conf) 安装到 `/etc/systemd/system/xmu-judge-nginx.service.d/`。执行 `sudo systemctl daemon-reload` 并单独重启 `xmu-judge-nginx`，使附加组生效。
2. 将 [deploy-certificate.sh](scripts/https/deploy-certificate.sh) 安装为 `/etc/letsencrypt/renewal-hooks/deploy/xmu-judge`，属主 `root:root`，模式 `0750`。首次签发或恢复证书后，执行 `sudo env RENEWED_LINEAGE=/etc/letsencrypt/live/xmuxcpc.cn /etc/letsencrypt/renewal-hooks/deploy/xmu-judge`。不要将证书私钥放进仓库或迁移包。
3. 将 [tls.conf](scripts/https/tls.conf) 和 [redirect.conf](scripts/https/redirect.conf) 安装到 `/etc/xmu-judge/`。已配置 [QOJ 桌面](docs/qoj.md) 时，保留本机的 `include /etc/xmu-judge/qoj-desktop.conf;`。在应用的 `server` 块加入 `include /etc/xmu-judge/tls.conf;`，保留 `listen 127.0.0.1:3188;` 和所有 FastCGI 参数。用本机 Nginx 校验配置后重载。验证 HTTPS 成功后，将原有的 `include /etc/xmu-judge/listen.conf;` 从应用块移除，在 `http` 块加入 `include /etc/xmu-judge/redirect.conf;`。端口 80 和 8080 统一跳转至 HTTPS。
4. 每次修改后用 `sudo /var/lib/xmu-judge/lan/dist/usr/sbin/nginx -p /var/lib/xmu-judge/lan/ -c /var/lib/xmu-judge/lan/nginx.conf -t -e stderr` 检查，再执行 `sudo systemctl reload xmu-judge-nginx`。复查两个地址族、登录跳转、本机入口与评测进程。若接入失败，恢复备份配置并重新检查、重载。

## 通过 Tailscale 访问校内站点

连入同一 Tailscale 网络后，仍用 [xmuxcpc.cn](https://xmuxcpc.cn/) 访问。Nginx 按域名选择证书，直接用 IP 访问 HTTPS 会握手失败。评委后台仍走 SSH 隧道。

在服务器上用 `dig +short xmuxcpc.cn A`、`dig +short xmuxcpc.cn AAAA` 与 `ip -brief address` 核对地址。只发布已绑定在本机的两个校园网地址，IPv4 用 `/32`，IPv6 用 `/128`。流量在本机交付，保持 IP 转发关闭，不发布校园网网段。

1. 用 `sudo tailscale get advertise-routes` 记下原值。原值为空时，执行 `sudo tailscale set --advertise-routes='<本机 IPv4>/32,<本机 IPv6>/128'`，先替换两个占位符。原值非空时须合并已有路由。
2. 在 [Tailscale 管理台](https://login.tailscale.com/admin/machines) 选择 `xmuoj`，在 Subnets → Review 中批准这两条路由并保存。Linux 客户端默认不接收子网路由，如需接收，在客户端执行 `sudo tailscale set --accept-routes`。
3. 从校外客户端分别运行 `curl -4fsSI https://xmuxcpc.cn/` 和 `curl -6fsSI https://xmuxcpc.cn/`，检查证书及响应。若失败，在服务器上运行 `tailscale ip -4`，将结果代入客户端的 `curl --resolve 'xmuxcpc.cn:443:<Tailscale IPv4>' -fsSI https://xmuxcpc.cn/`，直接检查站点。
4. 校园网地址变更时同步更新域名解析和主机路由，重新审批。回退时将 `--advertise-routes` 恢复为原值，原值为空时执行 `sudo tailscale set --advertise-routes=''`。

## 开放自助注册

新实例通过 `fixtures/seed.php` 创建 Individual 和 Team 时默认开放注册。已有实例先备份，执行 `scripts/members.sql` 和 `scripts/email.sql`，配置发信后再部署扩展。确认 `/register` 由 `xmu_register` 处理后，在后台的参赛组别设置中启用对应的 self-registration，也可以执行以下 SQL。

```sql
UPDATE team_category SET allow_self_registration = 1 WHERE externalid IN ('xmu-solo', 'xmu-team');
```

设为 0 即可暂停相应组别的新注册，不影响已有账号。回退到原版 DOMjudge 表单前先关闭两个开关。保留新增列和邀请表，避免丢失上线后填写的资料。生产入口应配置 HTTPS。参考 `scripts/lan-nginx.conf` 对两个注册路径的 POST 请求限速，保留现网监听地址。

个人账号在 `/register` 注册，先验证邮箱，再填写个人资料。注册和修改资料时，姓名都只能填写汉字。系统不核验学籍。已登录的个人选手在 `/register/team` 创建队伍，自动成为队长，在 `/team/teams` 管理邀请。队长按个人用户名邀请队员，队员登录个人账号确认。注册只授予普通选手角色。个人账号可在题库创建私有题目。只有管理员或评委可以办赛。

在隔离测试库部署扩展并开启两个组别后，可用 `python3 tests/registration.py --isolated-url http://127.0.0.1:54982 --maildir /path/to/test-inbox` 检查注册、资料和邀请。端口换成隔离实例的实际端口。此脚本会创建模拟账号和队伍，切勿指向生产库。

## 保持登录

升级前备份数据库与 DOMserver，用具备 ALTER 权限的账号执行 `scripts/sessions.sql`。脚本为 Symfony 的 `sessions` 表增加可空的登录信息列和索引，可重复执行。退出、过期清理时会话和设备信息一同删除。回退扩展时可保留新增列，勿用旧备份恢复已退出的会话。

网页表单勾选「保持登录」后，浏览器 Cookie 和服务端会话随访问续期 90 天，评委和管理员账号也适用。取消勾选后沿用浏览器临时 Cookie 和 PHP 默认会话时限。API 认证不签发长期 Cookie。改密、停用账号、变更角色或改绑参赛身份后，旧登录失效。

右上角账号菜单中的「登录管理」对应 `/account/sessions`。一行代表一个有效的浏览器会话，关闭窗口后记录可能保留至服务端过期。升级前的登录保留原有期限，在下次访问时登记设备，原登录时间未知时显示「—」。

在隔离实例上运行 `python3 tests/login_session.py --isolated-url http://127.0.0.1:54982 --username xmu-solo`，按实际端口和测试账号替换参数。测试会退出该账号在其他浏览器上的登录。分别用选手、队伍和管理测试账号检查浏览器重启、多端登录、续期和远程退出。

## 邮箱验证和密码找回

先备份数据库和 DOMserver，再运行 `scripts/email.sql`。脚本只新增 `xmu_email_code` 和 `xmu_email_limit`，可重复执行。无需修改已有用户或预先标记邮箱。升级时确认 Web 进程可读 DOMserver 的 `etc` 目录，PHP 的 cURL 支持 SMTP、SMTPS 和系统 CA。Nginx 按 `scripts/lan-nginx.conf` 对 `/forgot-password` 和登录页限速。

以部署账号在服务器终端运行 `python3 scripts/configure-mail.py /path/to/domserver/etc`。使用厦大学生邮箱时可加 `--xmu-student`，校内实例的目录参数可省略。在[学校邮箱设置](https://inc.xmu.edu.cn/info/1201/1611.htm)单独生成客户端专用密码。发件人可填获准使用的别名，登录名填实际邮箱账号。发件地址对收件人可见。配置工具验证 TLS 证书和登录后原子写入 `etc/xmu-mail.json`，权限为 0640，组与该目录一致。不要把配置放进仓库、站点公开目录或迁移包。更换专用密码时再次运行同一命令，验证后再撤销旧密码，无需重载服务。

注册和找回使用不同的 6 位验证码。每个验证码限用一次，10 分钟过期，连续错 5 次后作废，重发覆盖同用途旧码。同一邮箱每 60 秒至多发送一次，每小时最多 5 次，每个来源地址每小时 30 次，全站每小时 300 次。个人注册验证通过后，原会话有 30 分钟填写资料，换邮箱需要重新验证。发信在 PHP-FPM 返回响应后执行。找回页面对有无账号都给出相同提示，投递失败时检查 PHP 日志中的发信错误和服务商额度。缺少配置时注册和找回不会放行，已有账号仍可登录。

仅邮箱绑定唯一、账号和参赛身份均启用且只有选手角色的用户可使用邮箱登录和找回。原用户名优先。没有邮箱或多人使用同一邮箱时，管理员先核实身份，再从「人员 → 登录账号」更正。关闭注册不影响已有账号找回。改密后旧会话失效，用户须重新登录。回退时恢复原扩展及 Nginx 配置，清理应用缓存并重载对应服务。保留新增表和用户的新密码，不要用旧备份覆盖改密后的账号。

测试时配置独立数据库和本机 TLS 模拟 SMTP 服务，每封邮件保存为一个私有的 `.eml` 文件。给一个预置普通选手绑定未用过的模拟邮箱。以下命令会注册模拟账号并重置该测试选手的密码，仅限一次性实例。测试结束后删除模拟邮件和临时配置。

```bash
python3 tests/email_accounts.py --isolated-url http://127.0.0.1:54982 --maildir /path/to/test-inbox --legacy-email old@example.invalid
```

## 创建账号与开赛

1. 需要手动开通时，在 **人员 → 选手与队伍** 中为每名选手选择「个人组」，为每支队伍选择「团队组」。勾选「创建新账号」，保存后在 **人员 → 登录账号** 中设置独立的用户名和密码。每名选手或每支队伍只允许一个启用的参赛账号。
2. 在队伍详情中点击「管理团队成员」，或从评委工作台打开「人员 → 绑定队员」（`/jury/xmu-members`）。从个人账号中指定 1 名队长和最多 2 名队员。同一人可以同时加入多支队伍，每队只能占一个席位。
3. 个人赛用个人账号登录，尚无资料的选手首次提交前填写学号、年级、学院、中文姓名和性别。升级后核对本人、管理员及其他访问者可见的资料范围。网站检查资料格式和学号唯一性，未对接校方学籍系统。
4. 团队赛用队伍账号登录。从右上角账号菜单打开「修改资料」或点击团队榜单中的队名查看名单，显示队内角色和比赛昵称。更改名单不改变登录权限。要限定队长操作，请只向队长发放队伍密码，换队长时更新密码。
5. 更换账号需先退出，再用另一个账号登录。检查个人账号和队伍账号各自只能提交到同组比赛，且不能打开对方的私有提交。原生 DOMjudge 提交 API 也使用对应账号，`team_id` 如有填写，必须与当前账号的参赛者外部 ID 一致。

## 比赛设置

- 在评委后台的 **比赛** 中点击「新建比赛」，选择「个人组」或「团队组」，再配置本场题目。同组账号须在比赛列表点击「报名」后方可参赛并上榜。原生比赛 JSON 导入不支持指定这一类型，请用后台表单建赛。
- 「计入赛季积分」默认不勾选。可在开赛前勾选或取消并保存。开赛时间必须晚于指定为积分赛的时间。到达开赛时间后，后台表单会锁定此选项，也不能再将开赛时间改到未来。
- 在新服务器上按[官方 Judgehost 文档](https://www.domjudge.org/docs/manual/9.0/install-judgehost.html)部署评测机，逐种验题开放的语言。正式开赛前，请验证两种账号的参赛权限，以及提交、评测、重判、封榜和解冻流程。

用 Python Playwright 和 Chromium 运行 `python3 tests/preview.py http://127.0.0.1:3188`，可检查访客导航、赛季成绩、登录跳转和 API 访问限制。在有归档示例题的隔离实例上，追加 `--username xmu-solo` 并按提示输入测试密码，检查登录回跳、筛选、题库、下载、评测查询和退出。脚本不会提交代码。

## 赛后训练

安装或更新扩展前，请先执行 `scripts/practice.sql`。该脚本只创建用于标记补题提交的 `xmu_upsolve` 表，保留已有表和数据。

比赛题通过 DOMjudge 的 `(cid, shortname)` 唯一定位。`probid` 用作表间外键，沿用原值，无需改表或重编历史记录。选手端不再用 `/p/{pid}` 查看、提交比赛题。补题使用 `/practice/{cid}/problem/{label}` 和 `/team/practice/{cid}/submit/{label}`。评测详情按提交号访问，历史重号用 `history` 指定原场次。选手 API 也使用场内题号，评测机与内部事件沿用原标识。旧版命令行工具仍可提交正式赛和 VP，按全站数字题号补题的入口已停用。

公开比赛结束并解冻后，从「比赛」进入原场，或从右上角「补题情况」（`/tracker`）点题号进入。个人和队伍账号分别统计同组各场的进度。同一题在不同场次独立统计，虚拟参赛与补题分开标记。超过停用时间后仍可练习，取消公开或禁用比赛会关闭入口。

在 **Problemset** 查看题面，用 **Submit** 提交补题。比赛须允许提交，题目和语言须允许提交并开启评测。提交后回到本场 **Home** 查看结果。补题记录可在「评测」的「我的提交」中查看，赛后榜单不显示补题标记（虚拟参赛者按打星队显示）。赛后任务使用低优先级的原生评测队列，由独立的 Judgehost 执行。赛后提交不产生比赛气球，不写入正式赛事事件流，也不影响赛时过题数、罚时或 Rating。

在 **Scoreboard** 中点击其他选手或队伍已通过的题格，可查看赛时通过的源码。同一题格有多份通过记录时，点击提交号切换。只有保存了源文件的有效通过提交可供查看。

非赛时，只有与比赛同组且有提交权限的账号才能查看对手源码。有正式比赛进行时暂不开放。关闭 `show_teams_submissions` 后，榜单不再提供对手的源码链接，已有链接也无法打开。

上线前，用隔离实例中已结束并解冻的练习赛确认补题通过后个人进度更新，原榜颜色、提交次数和排名不变。分别用 Individual 和 Team 账号进入同组比赛，从 **Scoreboard** 查看对手的通过代码并切换提交号。再用访客和跨组账号打开同一链接，确认无法查看源码。

分别从 **Submissions** 的题格和提交行打开详情，确认同一题的多次提交按时间倒序排列，退出并用另一个账号登录后只能查看当前账号的记录。Judgehost 未连接时，新提交只会等待评测。

## 赛季积分

个人榜和团队榜分别位于 `/rating/solo` 和 `/rating/team`。两组独立排名，每个自然年为一个赛季。跨年比赛计入开赛年份，以北京时间为准。

积分规则的 LaTeX 公式已用 KaTeX 预渲染，样式和数学字体随扩展安装。修改公式时，在装有 `katex@0.19.1` 的开发环境运行 `node scripts/render-rating.cjs`，再更新扩展即可。服务器无需安装 Node.js。

只统计赛前指定且仍启用的公开 ICPC 积分赛。比赛结束并解冻后才计分，未封榜的比赛在结束后即可计分。普通训练和赛后补题不计入正式榜。

### 单场得分

公开榜上分值大于 0 的题目为有效题。每题只算一道，隐藏题和零分题不算。若解出有效题的选手不足 4 人或队伍不足 4 支，整场不计入赛季。

单场得分为解题分与名次分之和，最多 100 分。未解出有效题得 0 分。

- **解题分** = 80 × 解题数 ÷ D。比较本场最高解题数与有效题数的三分之一，取较大值作为 D，不取整。
- **名次分** = 20 × (N − R) ÷ (N − 1)。N 为解出有效题的选手或队伍数。只保留这些选手或队伍，按本场 ICPC 名次重新编号。R 取并列者所占名次的平均值。

### 赛季排名

按开赛时间取本组最近 8 场有效积分赛。每人或每队取其中得分最高的 6 场求平均。全组不足 6 场时，按全组实际场数求平均。

赛时提交过有效题但未通过，得 0 分，计为参赛。被裁判忽略的提交不算。缺席也按 0 分计算，平均分的分母不变。

排名按未舍入的积分计算，同分并列，并列后跳过相应名次。

## 单独导入试题

在原生后台逐个导入 `problem-packages/xmu-A.zip` 至 `xmu-J.zip`。如果已经运行初始化脚本，不需要重复导入。单独导题不会启用参赛类型限制或赛季积分榜。

题库共 10 道示例题，含 14 组样例和 78 组非样例测试。D 题的 10 万场讲座输入从随包的 `problem-packages/xmu-D.zip` 读取，请保留目录结构。可运行 `python3 tests/problems.py` 核对。升级扩展不会改动已导入的题目。HTML 题面保留 LaTeX 源码并内嵌 MathML。

## 评测机维护

`xmuoj` 使用 DOMjudge 9.0.2。`xmuoj-1`、`xmuoj-2`、`xmuoj-3` 的编译和运行任务分别绑定逻辑 CPU 1、2、3，位于 3 个不同的物理核上。评测任务不绑定 CPU 0，给网站、数据库和系统服务留出调度空间。系统未强制隔离这些核，其他进程仍可在其上运行。

`xmu-judge-worker@.service` 模板以 `djjudge` 运行 `/opt/domjudge/judgehost` 中的守护进程。3 个实例分别使用 `domjudge-run-1`、`domjudge-run-2`、`domjudge-run-3` 运行提交程序，共用 `/chroot/domjudge`。评测机通过本机 `http://127.0.0.1:3188/api/v4` 回传结果。凭据在评测机的 `etc/restapi.secret`，不要写入仓库。

```bash
systemctl is-enabled xmu-judge-worker@{1,2,3}.service
systemctl status xmu-judge-worker@{1,2,3}.service xmu-judge-cgroups.service
for i in 1 2 3
do
    sudo journalctl -u "xmu-judge-worker@$i.service" -t php -n 30 --no-pager
done
```

在 [Jury 评测机列表](http://127.0.0.1:3188/jury/judgehosts) 逐个确认 3 个实例已启用且心跳正常。各实例实际评测对应语言后才会上报版本，可在 [编译器与运行环境](http://127.0.0.1:3188/jury/versions) 核对。

[官方语言配置](https://github.com/DOMjudge/domjudge/blob/9.0.2/webapp/src/DataFixtures/DefaultData/LanguageFixture.php)默认允许提交 C、C++、Java 和 Python 3。本站保留 23 种预置语言和单独安装的 `cpp23`。正式赛、虚拟赛和补题的提交框只提供 C++23、C、Java、Python 3 和 Kotlin，仍受评委设置的语言限制。粘贴 Kotlin 顶层 `main` 时，默认文件名为 `Main.kt`，入口填 `MainKt`。

更新编译器时，先在 Jury 暂停分配新任务，等在途评测结束后再维护隔离环境。除 `dj_make_chroot` 默认包外，本机在隔离环境内安装了以下软件包及其依赖。

```text
python3 gnat gawk mono-mcs libmono-system-core4.0-cil gfortran ghc libgmp-dev nodejs kotlin lua5.4 ocaml-nox fp-compiler perl swi-prolog-nox r-base-core ruby rustc scala clang libicu-dev libcurl4-openssl-dev libxml2-dev libsqlite3-dev libncurses-dev zlib1g-dev libedit-dev libz3-dev libpython3-dev libblocksruntime-dev libstdc++-13-dev libbsd-dev unzip file
```

- 使用 [Swift 官方工具链](https://www.swift.org/install/linux/tarball/)的 Ubuntu 24.04 x86_64 版本 6.1.2。校验发布签名后解压至隔离环境的 `/usr/local/swift`，在 `/usr/bin` 增加指向其 `usr/bin/swift` 和 `usr/bin/swiftc` 的链接。
- GHC 更新后，从隔离环境的 `/var/lib/ghc/package.conf.d` 同步包索引到 `/usr/lib/ghc/lib/judge-package-db`，确认 `/usr/lib/ghc/lib/package.conf.d` 指向该目录。执行时仅挂载指定的只读子目录。
- Kotlin 的 `/usr/share/kotlin/kotlinc/build.txt` 取自软件包上游版本号。POSIX shell 的 `/usr/share/doc/dash/judge-version` 由 `dpkg-query -W dash` 生成。
- R 需要可写的临时目录。本站在 9.0.2 的评测机目录应用了 [补丁](scripts/judgehost-9.0.2.patch)，并在工作进程配置中设置 `DOMJUDGE_CREATE_WRITABLE_TEMP_DIR=1`。仅 R 启用该目录，每次运行后撤回访问权限。
- [语言配置脚本](scripts/judge-languages.php)为 GNU Awk 新建编译脚本版本并调整部分版本查询命令。仅在目标实例具备上述运行环境、且需要全部开放时执行 `php scripts/judge-languages.php /path/to/domserver/webapp --enable-all`。脚本不修改已有比赛的语言白名单。
- 更新后在独立测试实例逐种验题，确认全部测试点、编译记录和版本信息，再恢复线上任务分配。本站 2026 年 12 月的验证使用「鼓浪屿渡轮」，23 种语言各跑 10 个测试点。

### 新增 GNU C++23

现有 `cpp` 保持原样，G++ 13.3 默认使用 GNU++17。`cpp23` 运行独立编译脚本，在原有的 `-Wall -O2 -static -pipe` 参数上增加 `-std=gnu++23`。比赛提交框将 `.cpp`、`.cc`、`.cxx`、`.c++` 识别为 C++23。旧版 `submit` 客户端在正式赛和虚拟赛发送的 `cpp` 也按 `cpp23` 提交。

先在隔离环境验证各评测机的编译器和静态库，再部署网页扩展，最后为目标数据库安装语言。新实例或仅迁移扩展时执行以下命令。按完整数据库备份恢复时，只需执行第二条核对配置。

```bash
/etc/xmu-judge/cli php scripts/judge-cpp23.php /var/lib/xmu-judge/domserver/webapp --enable
/etc/xmu-judge/cli php scripts/judge-cpp23.php /var/lib/xmu-judge/domserver/webapp --check
```

安装脚本保留原来的语言、编译脚本和历史判定，重复执行会检查已有配置。若需要暂停新提交，在评委端关闭 `cpp23` 的允许提交选项，保留已有任务使用的可执行文件。

本站 G++ 13.3 和 libstdc++ 13 支持 `if consteval`、`std::expected` 和 `std::byteswap`，尚未提供 `std::print`。可查阅 [GCC 语言特性表](https://gcc.gnu.org/projects/cxx-status.html#cxx23) 和 [libstdc++ 支持情况](https://gcc.gnu.org/onlinedocs/libstdc++/manual/status.html) 确认所需特性。
