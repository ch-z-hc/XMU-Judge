# XMU Judge

厦门大学程序设计竞赛训练平台，基于 [DOMjudge 9.0.2](https://www.domjudge.org/download) 构建。支持虚拟参赛和赛后补题，个人赛与团队赛分别计算赛季积分。

在厦大校园网内，可从 [XMU XCPC 首页](https://xmuxcpc.cn/) 查看[赛季成绩](https://xmuxcpc.cn/seasons)。登录后可[参加比赛](https://xmuxcpc.cn/contests)或在[题库](https://xmuxcpc.cn/p)练习。

## 本机预览（Windows）

安装 Git，按[预览指南](docs/guide.md#本机预览)配置 WSL 2（`Ubuntu-24.04`），然后在 PowerShell 中运行以下命令。

```powershell
git clone https://github.com/ch-z-hc/XMU-Judge.git
cd XMU-Judge
.\Start.cmd
```

首次启动时比赛列表为空。用 `.\Accounts.cmd` 查看测试账号，按示例[创建训练赛](docs/guide.md#开一场团队训练赛)。运行 `.\Stop.cmd` 停止预览。

**本机预览不启动评测机，提交会一直排队。**

## 文档

- [参赛与办赛指南](docs/guide.md)
- [部署与迁移](MIGRATION.md)
- [界面说明](DESIGN.md)
