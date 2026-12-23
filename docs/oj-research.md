# XMU Judge 的训练与办赛功能调研

2026 年 12 月 16 日，基于 XMU Judge `9b07a8c`（DOMjudge 9.0.2）。

> 下文保留调研时的复现记录。后续已修复题库返回筛选、增加[赛前检查](guide.md#发布训练赛与题库出题)、按在线评测机上报显示版本，并移除题库通过率。D 题新增 10 万场讲座的测试，新题包共 78 组非样例数据。

如果只加一个功能，我会在赛后的 Problemset 上加一张补题表。周六打完团队赛，周日想自己再写一遍队友过的题，怎么找出「队伍已过、我还没过」的那几道？现在要对照赛时榜和个人题库。想看全队后来补了哪些，还要换回队伍账号，从 [Home](../extension/templates/xmu/partials/practice_records.html.twig) 进入本场补题记录。

如果近期要办积分赛，先验评测机和题目。本机预览的评测页提示没有在线评测机，发布比赛时检查通过也不能说明标程跑过。

| 建议顺序 | 改动 | 怎样判断做完了 |
| --- | --- | --- |
| 先修 | 返回题库时恢复筛选 | 打开题目再返回，搜索条件与匹配行数一致 |
| 日常训练优先 | 同组补题表、按状态找题、恢复草稿 | 能从上场没过的题继续写，刷新后代码还在 |
| 办积分赛前 | 赛前试判、提示旧题与公开数据 | 每题能查标程、预期错解和当前数据版本的验证结果 |
| 接下来 | 团队成绩与个人进度对照、题解、专题题单 | 能把「队伍已过、我还没过」的题选出来，编成下周练习 |
| 按需求再做 | 限时重打、在线运行样例 | 各自独立计时或排队，不影响正式榜和正式评测 |

## 一场团队赛结束后

本机的个人赛和团队赛各有 10 道题，两场的题目 ID 集合完全相同，题库去重后也是 10 道。这个例子正好说明，按场次复盘和按题目统计个人进度需要分开。

下面是建议的对照方式。题名取自[仓库示例](../fixtures/problems.json)，提交情况为假设。选手登录个人账号后，在已解冻的公开榜选中要对照的队伍。

| 题目 | 该队赛时 | 我的个人记录 | 可以直接做什么 |
| --- | --- | --- | --- |
| C 白城看潮 | 第 48 分钟 AC | 赛前已通过 | 查看自己的通过代码 |
| D 南强讲座 | 第 96 分钟 AC | 未提交 | 自己写一遍 |
| E 环岛骑行 | 2 次 WA | 赛后已通过 | 查看这次提交 |
| H 芙蓉湖栈桥 | 未提交 | 1 次 WA，未通过 | 继续修改 |

勾选「我还没过」只剩 D、H。再选「队伍已过」就只剩 D。表中只有 C、D 计入队伍赛时成绩。个人通过只表示个人账号有 AC，队伍通过也无法说明是哪名成员想出或写出了赛时解法。

### 先做同组补题，再做个人对照

1. 第一版只读当前参赛账号。在归档题卡上显示「赛时通过」「赛后补过」「尝试未过」「未交」，待判单列。优先提供「只看未过」和「继续修改」。从原场进入，提交、看记录、返回题目都保留场次和题号。正式 Scoreboard、滚榜和赛季积分沿用原有规则。
2. 第二版允许个人从公开终榜选一支队伍对照，只读公开赛时成绩和本人记录。队员可以换队，现有[成员表](../scripts/members.sql)没有每场名单快照，不能用今天的名单追认往届参赛经历。也不能凭队员关系读取队伍私有源码。
3. 同一题有可提交的个人场次时，明确写出练习记在哪一场。只有团队场次时，先保留「加入待练」，继续用队伍账号补题。要让个人独立提交，需要另设个人练习入口，把记录和原团队成绩分开。

这里有个容易漏掉的细节。现有[题库入口](../extension/src/Controller/XmuProblemsetController.php)按题目选一个来源，优先匹配账号组别。[归档列表](../extension/src/Service/XmuPractice.php)按开赛时间倒序排列，因此同组多次复用时默认取较新的一场。[从原场补题](../extension/src/Controller/XmuPracticeSubmitController.php)则带有明确的 `cid`。两条路径最后都写入 `xmu_upsolve`。

验收时可以安排两场个人赛复用一道题。选手只在后一场补过，前一场可以显示「其他场次已过」，但「我的本场补题记录」应为空。再将唯一的 AC 重判为 WA，确认两处进度都能回退。赛时成绩读取[原榜](../extension/src/Controller/XmuPracticeController.php)，补题按场次、参赛账号和题目匹配有效提交，只用已允许展示的判定。[积分计算](../extension/src/Controller/XmuRatingController.php)继续排除赛后提交。

## 其他 OJ 有哪些做法值得借鉴

| 平台或工具 | 可核对的做法 | 在 XMU Judge 中怎么用 |
| --- | --- | --- |
| AtCoder Problems | 这个独立工具按比赛列出[题目和提交用时](https://github.com/kenkoooo/AtCoderProblems/blob/c22ce6177adf7ce7ffd1bccc541c63d87b514c86/atcoder-problems-frontend/src/pages/TablePage/ContestTable.tsx#L86-L141)，[区分赛前、赛中通过](https://github.com/kenkoooo/AtCoderProblems/blob/c22ce6177adf7ce7ffd1bccc541c63d87b514c86/atcoder-problems-frontend/src/utils/TableColor.ts#L92-L111)，也能统计[未通过与未提交](https://kenkoooo.com/atcoder/book/en/progress.html)。 | 先让选手一眼找出卡过的题。过题时间取首次有效 AC，重复提交不增加通过题数。 |
| AtCoder | [ABC 400](https://atcoder.jp/contests/abc400/editorial?lang=en) 按题列题解，正式榜和虚拟榜各有入口。官方也介绍了[如何用旧赛限时训练](https://atcoder.jp/posts/677)。 | 归档题卡加题解链接。未读时收起标题和算法提示，避免提前泄题。 |
| DMOJ | [题解模型](https://github.com/DMOJ/online-judge/blob/6aaddea6aaeabf4927b83787714509ff9fff8897/judge/models/problem.py#L550-L575)有公开开关和发布时间。[虚拟参赛](https://github.com/DMOJ/online-judge/blob/6aaddea6aaeabf4927b83787714509ff9fff8897/judge/models/contest.py#L513-L606)单独记录第几次参加和实际开始时间。 | 先让出题人提前写题解，解冻后按设置开放。以后做虚拟赛时，一次重打对应一条独立参赛记录。 |
| Codeforces | [题库](https://codeforces.com/problemset?locale=en)可按难度范围和标签找题，题目旁有通过人数入口。 | 先加来源、做题状态和可隐藏的专题标签。小规模校赛暂时用出题人标注的难度。 |
| Hydro | [训练章节](https://github.com/hydro-dev/Hydro/blob/e339264e9467ada54f41b0b3d7a7f4960a0d411b/packages/hydrooj/src/model/training.ts#L59-L81)根据前置章节和题目完成情况区分开放、进行中和完成。 | 先支持教练把几场比赛的题编成有序题单。等到确实有分阶段课程，再加前置条件。 |
| 洛谷 | [团队作业](https://help.luogu.com.cn/manual/luogu/team/)可以指定成员和截止日期，截止后提交不算作业成绩。[在线 IDE](https://help.luogu.com.cn/manual/luogu/faq) 能直接运行题面样例。 | 周训练可以同时显示「截止时完成」和「后来补过」。运行样例要与正式提交分开排队、分开统计。 |
| 青岛大学 OJ | 题目页[离开路由时保存](https://github.com/QingdaoU/OnlineJudgeFE/blob/44fa4744c21ad5098c21b1c5d974f4413a171319/src/pages/oj/views/problem/Problem.vue#L494-L504)代码、语言和主题，[再次进入时恢复](https://github.com/QingdaoU/OnlineJudgeFE/blob/44fa4744c21ad5098c21b1c5d974f4413a171319/src/pages/oj/views/problem/Problem.vue#L262-L273)。 | XMU 还要处理刷新、断网和机房共用电脑。建议先做当前标签页内的草稿恢复。 |
| DOMjudge 和 Kattis problemtools | DOMjudge 的 [Config checker 和 Judging Verifier](https://www.domjudge.org/docs/manual/9.0/config-basic.html) 分别检查配置和评委程序的判定。[验题工具](https://github.com/Kattis/problemtools)会[检查参考解并核对判定规则](https://github.com/Kattis/problemtools/blob/d44e13096d5412968214113e3cefa2e465047bee/problemtools/checks/submissions.py#L120-L292)。 | 个人办赛页只展示验题结论。可信程序由管理员在评测环境验证，沿用现有题包导入限制。 |

## 找题和写题时的三个问题

### 返回题库后，搜索框和结果不一致

在本机 `/public/p` 搜 `#11` 或「鼓浪屿渡轮」，只剩 1 道题。点进题目再后退，搜索词还在，列表却出现 10 道题。再触发一次输入事件，列表恢复到 1 道。

用 Chromium 145 在 1440 px 和 390 px 两种视口各测了 3 次。保留原脚本时，6 次都复现。只在测试浏览器里让[题库筛选函数](../extension/public/js/custom/xmu-theme.js)在 `pageshow` 后的下一帧重新执行，6 次都正确显示 1 道题。这个试验没有修改站点。可以把这段往返操作补到[公开页测试](../tests/preview.py)中，现有测试只检查输入时的筛选。

再往前做一步，把题号、来源比赛、状态写入 URL，方便返回和分享。现有[题库列表](../extension/templates/xmu/problemset/index.html.twig)已经显示通过、待判和尝试未过的图标。「我的」指题目管理范围，建议单独标成「我管理的题」。选手用「尝试未过」「未提交」筛题，教练可分享固定场次链接，打开后按各自账号计算进度。

### 登录过期后，刷新前还要手动复制代码

[提交脚本](../extension/public/js/custom/xmu-navigation.js)已经拦截重复点击，并在超时后提示先查记录。切换粘贴和文件时暂存了部分表单状态，[题库编辑器](../extension/public/js/xmu-problem-submit.js)仍缺少刷新后的恢复入口。

建议在当前标签页按账号、参赛身份、场次、题号、语言暂存文本，恢复前显示保存时间，允许丢弃。收到提交编号后只清掉对应版本，超时保留草稿并链接到该题的「我的提交」，避免自动重发。退出时清理，公共机房可关闭。用 A 账号写一半、刷新、切换到 B 账号，确认恢复提示不会串号。上传文件仍由本人重新选择。

### 看完 WA，还得手动找出错位置

现在的[提交详情](../extension/templates/xmu/problemset/submission.html.twig)已经能看源码、编译日志和逐点结果。建议自动展开首个已执行且失败的测试点。普通文本比较题按比较器规则标出首个不同的词和行号，并提供「用这次代码继续修改」。保留现有[数据开放条件和 4 KiB 预览上限](../extension/src/Controller/XmuProblemsetController.php)。如果预览被截断且可见部分相同，只写「预览范围内未发现差异」。特殊评测以评测程序反馈为准。

## 办赛时，怎样知道题目能用

[个人办赛的发布检查](../extension/src/Controller/XmuManageContestController.php)会检查开赛时间、题目是否允许提交和评测，以及是否至少有一组完整的非样例数据。[评测状态提示](../extension/src/Twig/XmuUpsolveExtension.php)已经能报告评测机离线和队列积压。建议在办赛页提前显示这些信息，并把「数据齐全」「环境可用」「试判符合预期」分开列。

### 用仓库里的两道题试一遍

本地解压核对了 [10 个示例题包](../problem-packages/)，14 组样例和 77 组非样例与 [JSON](../fixtures/problems.json) 按去掉首尾空白后的输入输出配对一致。题包均未附带 `submissions/` 下的参考程序。以下计算在本机离线完成。

| 题目 | 做了什么 | 结果和用途 |
| --- | --- | --- |
| A 鼓浪屿渡轮 | 对照向上取整与一种常见边界错误。错误版本在 `n <= k` 时一律输出 1，其余情况正常计算。 | 2 组样例全对，8 组非样例仅错 `0 45`，答案应为 0。若不小心删掉这一组，整题仍有数据，但这份错解也能全部通过。 |
| D 南强讲座 | 枚举讲座子集，按开始时间检查冲突，再求最大学分。 | 1 组样例和 7 组非样例全对。题面允许 10 万场，包内最多 9 场，最多只需枚举 512 个子集。用来演示流程够用，无法据此判断解法能否处理大数据。 |

### 哪些检查值得加

- 草稿阶段就显示每题的样例数、非样例数、可用语言和旧赛来源。对曾开放过整包下载的题明确提示。现有[数据开放规则](guide.md#题库与评测)会检查关联比赛是否全部结束并解冻，重新关闭下载无法收回已经发出的答案。旧题没有完整记录时标「公开历史未知」。
- 试判时让评委提交标程和有代表性的错解，必要时加一份预期超时的慢解。核对实际判定，尤其区分「预期 WA，实际编译失败」和「确实被测试数据卡掉」。题目数据、时限、比较器或评测环境变化后提示重验。个人上传仍走[现有普通题导入器](../extension/src/Service/XmuProblemArchive.php)，不自动运行包内程序。
- 开赛前按实际开放的语言分别试交。当前[语言菜单](../extension/templates/xmu/problemset/show.html.twig)把 GCC 13.3.0、Python 3.12 写在模板里，换评测机后可能失准。可参考[洛谷的环境说明](https://help.luogu.com.cn/manual/luogu/problem/judging)，只展示部署时核实过的版本和编译参数。临时离线可以保留草稿、提前排期，开赛前仍需拿到真实判定。
- 复用公开题时，检查比赛榜、题库通过率和公开评测列表是否遵守同一条发布时间规则。当前[题库统计和评测列表](../extension/src/Controller/XmuProblemsetController.php)主要按可见题号汇总。建议用两场复用同一道题的比赛验收。新场封榜期间保留旧场已公开的成绩，新场受限的结果等允许公开后再计入。测试数据下载仍按所有启用场次判断。原生榜按[提交时间决定封榜范围](https://www.domjudge.org/docs/manual/9.0/config-basic.html)，还要覆盖封榜前提交、封榜后才判完的情况。

## 后续取舍

题解和专题题单可以先用很少的字段做起来。题解允许作者只写一条关键提示和一个完整讲解链接，按公开时间和比赛状态控制展示。选题时借鉴 [AtCoder Problems](https://kenkoooo.com/atcoder/book/en/virtual_contest.html) 的做法，允许排除参与者做过的题。校队训练更适合先提供「全员已过」和「有人已过」两种筛法，避免一名老队员做过就把新队员需要的题全部排除。

暂缓用通过率估题目难度。现有通过率按通过提交数除以总提交数计算。一个人提交 10 次才过和 10 个人各交一次只有 1 人过，结果都是 10%。先分别展示尝试人数、通过人数，团队赛按队计，赛时和补题分开统计。

限时重打适合经常错过周赛的同学。先观察需求，再做独立计时、虚拟榜和多次重打。公开题已经能下载答案，虚拟赛只作自测，不纳入赛季积分。在线运行样例也等评测机稳定后再做，先用现成的逐点输出改进调试体验。

## 核对范围

本机运行 `py -3 tests/preview.py http://127.0.0.1:3188` 通过，另做了题库往返测试和示例题包检查。浏览器只访问公开页面，登录后的流程按仓库源码核对。本次没有接入 Judgehost、发起真实提交、发布比赛或改动运行配置。其他平台依据链接中的公开页面、文档和源码，优先级是针对校队训练的建议，未做用户访谈或并发压测。
