# XMU Judge

厦门大学程序设计竞赛训练平台，基于 [DOMjudge 9.0.2](https://www.domjudge.org/download)。

在厦大校园网打开 [XMU XCPC 首页](https://xmuxcpc.cn/)，可查看[赛季成绩](https://xmuxcpc.cn/seasons)和[使用指南](https://xmuxcpc.cn/guide)。登录后可[参加比赛](https://xmuxcpc.cn/contests)、查看[补题情况](https://xmuxcpc.cn/tracker)。个人账号可在[我的题库](https://xmuxcpc.cn/p)出题。

<picture>
  <source media="(max-width: 960px)" srcset="docs/showcase-mobile.png">
  <img src="docs/showcase.png" alt="XMU Judge 模拟数据。虚拟赛榜单回放、QOJ 自动造题与错解验证、AI 改稿复测和赛季积分。">
</picture>

## 功能

- 个人赛和团队赛均支持 ICPC 与 CCPC 赛制及虚拟参赛。赛后补题不改变排名，终榜支持拖动顶部进度条与播放/暂停回放。
- 合并原 [XCPC-VP](https://github.com/ch-z-hc/XCPC-VP) 功能，收录 17 场 ICPC / CCPC 区域赛 SRK 榜单（`/vp`），沿用 DOMjudge 赛内榜单与 1x 回放体验（原始 SRK 数据来自 RankLand，许可见 `extension/public/data/vp/LICENSE`，AGPL-3.0）。
- 在网页或[命令行](cli/submit/README.md)提交代码，按权限查看评测详情、下载测试点。
- 个人账号可自建私有题或[从 QOJ 导入](docs/qoj.md)，用标程和错解[验题与对拍](docs/problem-building.md)。AI 补全程序和数据需逐次确认、复测并人工核对，草稿判题器由管理员审核启用。
- 管理员和评委可发布训练赛，支持赛前检查与赛后滚榜。
- 个人与团队分别计算赛季积分，取最近 8 场有效积分赛中最高的 6 场均分。
- 收录 2019–20 赛季起的 ICPC、CCPC 校队成绩和天梯赛个人奖项。

## 文档

- [参赛与办赛指南](docs/guide.md)
- [本机预览（Windows）](docs/guide.md#本机预览)
- [部署与迁移](MIGRATION.md)
- [界面说明](DESIGN.md)
