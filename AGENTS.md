# XMU Judge

本机全局协作约定见 `/home/xmu/.codex/AGENTS.md`。工作区位于 `xmuoj:/home/xmu/XMU-Judge`。先用 `git status --short` 核对现场，保留现有改动。

## 提交改动

每次改动后都必须先做相应验证，再用 `git commit` 提交本次改动，并用 `git push` 推送到 GitHub 的对应分支。提交前核对差异，只提交本次任务的改动。

## 界面文案

- 并列链接、操作和导航项用布局间距分隔，不用中点（`·`）作分隔符。
- 标题、字段名和按钮已能说明操作时，省去重复的说明段落。保留必要的输入要求、状态和错误提示。

## 校内站点

XMU Judge 只部署在校内服务器。首页、登录、比赛、题库、提交和赛季成绩统一使用 `xmuxcpc.cn`。当前没有独立的公网首页或公网反向代理。

- 从校园网分别用 IPv4 和 IPv6 访问 [首页](https://xmuxcpc.cn/) 和 [赛季成绩](https://xmuxcpc.cn/seasons)。未登录时，访问 [比赛列表](https://xmuxcpc.cn/contests) 或 [题库](https://xmuxcpc.cn/p) 应跳转到 [登录页](https://xmuxcpc.cn/login)。
- 访问 `80` 或 `8080` 端口时，Nginx 应返回 `308`，跳转到同一域名的 HTTPS 地址并保留路径和查询参数。
- 证书只覆盖 `xmuxcpc.cn`。续签时按 Certbot 提示手动更新 `_acme-challenge` 的 TXT 记录，签发后核对线上证书的域名和有效期。
- 管理端口只监听 `127.0.0.1:3188`，远程管理使用 SSH 隧道。数据库和评测机不对公网开放。

## 运行环境

- 证书续签和部署钩子见 [校园网站点的 HTTPS](MIGRATION.md#校园网站点的-https)。管理操作从客户端执行 `ssh -N -L 3188:127.0.0.1:3188 xmuoj`，通过 [本机隧道](http://127.0.0.1:3188/jury) 登录。
- 服务由 `xmu-judge.target` 管理。查看状态用 `systemctl status xmu-judge-{db,php,nginx}.service`。需要整站重启时用 `sudo systemctl restart xmu-judge.target`。README 中的 Windows 和 WSL 启停脚本仅供单独搭建开发环境。
- 运行目录为 `/var/lib/xmu-judge`，DOMserver 位于 `/var/lib/xmu-judge/domserver/webapp`。配置见 `/etc/xmu-judge` 与 `/var/lib/xmu-judge/lan`，日志见 `/var/log/xmu-judge` 和 `journalctl -u xmu-judge-db`。
- MariaDB 仅使用本机套接字。需要核对数据时可运行 `sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge`。沿用现有数据和账号。请勿将密钥、数据库或日志放入 Git 或公开目录。
- `xmu-judge-worker@1.service`、`xmu-judge-worker@2.service`、`xmu-judge-worker@3.service` 随整站启动。逐个核对评测机心跳、日志和编译器版本，详见[评测机维护](MIGRATION.md#评测机维护)。

## 更新和验证

在本目录编辑扩展。需要发布时，以 `xmu` 身份运行以下命令。若涉及数据库结构变动，先按 [迁移指南](MIGRATION.md) 核对相应脚本和数据保护措施。

```bash
base=/var/lib/xmu-judge
umask 0002
/etc/xmu-judge/cli bash scripts/extension.sh "$base/domserver/webapp" "$base/domjudge-9.0.2.tar.gz"
sudo systemctl reload xmu-judge-php
```

用 `python3 -B tests/problems.py` 检查题包，用 `/etc/xmu-judge/cli php tests/rating.php /var/lib/xmu-judge/domserver/webapp` 和 `/etc/xmu-judge/cli php tests/images.php /var/lib/xmu-judge/domserver/webapp` 检查积分与头像。浏览器回归使用带 Playwright 和 Chromium 的环境，运行 `python3 tests/preview.py http://127.0.0.1:3188`。
