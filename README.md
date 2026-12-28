# XMU Judge

厦门大学程序设计竞赛训练平台，基于 [DOMjudge 9.0.2](https://www.domjudge.org/download) 构建。

在厦大校园网内，可从 [XMU XCPC 首页](https://xmuxcpc.cn/) 查看[赛季成绩](https://xmuxcpc.cn/seasons)，登录后可[参加比赛](https://xmuxcpc.cn/contests)或在[题库](https://xmuxcpc.cn/p)练习。

<picture>
  <source media="(max-width: 960px)" srcset="docs/showcase-mobile.png">
  <img src="docs/showcase.png" alt="XMU Judge 功能示意图（模拟数据）。虚拟参赛按原赛进度回放榜单，QOJ 自动造题后验题标程和错解，出题人用 AI 改稿并复测，赛季积分取最近 8 场有效积分赛中最高的 6 场均分。">
</picture>

## 功能

- 支持个人赛与团队赛、虚拟参赛和赛后补题。
- 提供公开题库、在线提交、评测详情查看与测试数据下载。
- 支持 [QOJ 自动造题](docs/qoj.md)、[验题与错解对拍](docs/problem-building.md)。管理员和个人出题人可在验题时选择由 AI 补充输入校验器、生成器和参数、边界数据及对拍程序。本机先复测，改稿经本人采纳后生效。交接前请核对[出题文件与发布清单](docs/problem-building.md#出题文件与发布清单)。
- 个人与团队分别计算赛季积分，取最近 8 场有效积分赛中最高的 6 场均分。
- 收录 2019–20 赛季起的 ICPC / CCPC 区域赛与总决赛校队成绩。
- 管理员与评委可创建和发布训练赛，支持赛前检查与赛后滚榜；个人账号可在题库创建或导入私有题。

## 文档

- [参赛与办赛指南](docs/guide.md)
- [本机预览（Windows）](docs/guide.md#本机预览)
- [部署与迁移](MIGRATION.md)
- [界面说明](DESIGN.md)
