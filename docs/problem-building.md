# 题库验题

## 出一道题

1. 在[我的题目](https://xmuxcpc.cn/p/manage)中点「新建题目」，填写标题、时间、内存和题面。公开样例按输入和输出成对填写，直接出现在题面中。需要解释样例时写在「数据范围与提示」。预览后点「保存并进入验题」，也可以「只保存」。评委从比赛草稿新建题目时，保存后会自动配题并分配题号和颜色。
2. 进入「验题」查看题面检查。仅有排版或公式写法提醒时，可以核对并采纳复测通过的草稿，赛前检查仍要求修正。缺少必要章节或公式未闭合时，点「编辑题面」修正后重新验题。可粘贴或导入标程，按需沿用旧数据、手填正式点或使用生成器。手填答案留空时由标程生成，已有答案会与标程输出核对。
3. 没有标程时点「AI 补全并验题」，已有标程时点「开始验题」。确认后由 AI 检查并补全。复测通过后核对改动，确认采纳，再点测试点查看输入、答案、实际输出、用时和内存。长输出只预览开头，WA 会另列第一处差异。验题失败时表格展开首个异常点。勾选「只看异常点」可以隐藏其他点，符合预期的 WA 和 TLE 不算异常。
4. 题库「验题」列的绿勾表示当前版本验题通过。公开题的绿勾和详情页的「验题通过」对所有登录用户可见。草稿、报告和检查进度仅本人可见。「草稿通过」时，先核对待应用的数据或特判。「待复检」时，在报告中查看缺项并重新验题。
5. 普通题通过后可在「验题结果」点「下载验题包」。「应用到题目」会列出新旧样例数和正式点数，确认后才替换数据。已有提交、已发布、已锁定或绑定积分赛的题目不能在验题页替换数据。比赛仍需单独核对「本场评测机验题」。
6. 不能整包替换时，若按题目原规则验题通过并完整保留原数据，可点「追加 N 个正式点」。旧报告缺少完整文件时，本机只恢复新增点，不调用 AI 或重跑旧点。核对数量和关联比赛后点「确认追加」。原样例、正式点、题面和判题规则不变，历史提交不重判，成绩不变。

本人可编辑的未发布题可由作者追加。已发布或有导入历史的题仅限管理员本人操作，所有已发布的关联比赛都须结束并解冻。已有原生提交（含评测机验题）、关联积分赛、比赛锁定或封存、虚拟参赛进行中、全站正式赛期间均不能追加。

## 私有题提交

在有正式数据且可编辑的私有题上，作者和管理员可点「提交」。在线编写或上传单个 C++17、C++23 或 Python 3 文件，具体语言以本题开放范围为准。每个账号同时处理一份私有提交，正式比赛期间暂停。

提交按题目当前的样例、正式点和判题规则在本机隔离评测。结果在本题的「提交记录」中仅本人可见。私有提交不调用 AI，不改变验题状态，也不计入比赛和题库统计。题目版本变化后，旧结果会标注过期。

时间和内存限制在「编辑题面」中修改。管理员可以在每道题的详情页点击「删除题目」。确认后，已关联比赛或正式提交的题目只从题库移除，原比赛、提交和成绩保留，新比赛不能再选用。未关联的题目会连同测试数据和私有提交一起删除。

## 绿勾的条件

- 本轮 AI 已检查可读题面并确认判题方式，随后在本机使用正式规则跑完当前题目的全部数据。草稿特判、只读 AI 检查或仅本地验题均不能取得绿勾。
- 标程和不同于标程的对拍正解都要全部通过。输入校验器须拒绝空输入并接受合法点，生成器须带有效参数实际运行，典型错解须在正式点命中 WA。如另有慢解，也须在正式点命中 TLE。
- AI 指出的边界须对应实际手填点或生成参数。已沿用、逐字节核实的原题边界可以复用。若边界或错解只在新增点达标，须先确认应用或追加。testlib 的统计仅供参考。

旧报告保留程序、草稿和原有操作，不能沿用旧绿勾。题面、限制、测试点、附件或判题配置改变后需重新验题。

## AI 检查与验题

只有管理员和该题登记的出题人可以发起题库验题。评委身份或把题目加入自己创建的比赛都不会获得验题权限。出题人可验证自己能编辑的私有题。题目公开且所有启用的关联比赛结束并解冻后，出题人可以复验。复验不会解锁题面、样例、正式数据或题包下载。正式比赛期间，或本人、所在队伍正在参加包含本题的虚拟比赛时，暂停出题人对公开题的复验。

发起验题前，先配置或核对 AI 接口，并确认发送给模型服务商的内容。每次确认仅授权一次 AI 检查。普通账号需接入自己的 API（支持 DeepSeek、OpenAI、Anthropic、Google Gemini、阿里云百炼、智谱清言、月之暗面、火山方舟、硅基流动、OpenRouter 以及自定义 HTTPS 接口），API Key 经应用密钥加密后保存，可随时修改或清除；`admin` 和 `chzhc` 默认可使用本机 Codex，也可随时切换为自定义 API。再次验题或补充要求生成改稿时需重新确认。打开页面、取消确认、查看结果和采纳均不会调用模型。

- 确认后保存本次输入。后台先做 AI 检查，再自动验题，关掉页面仍会继续。不同题目可分别发起，全站最多同时检查 4 道题，其余按提交顺序排队。同一账号对同一道题只能有一项检查。可单独取消，已保存的输入仍然保留。
- 后台统一检查标程、输入校验器、生成器和参数、边界数据、典型错解及对拍正解，自动补齐缺项。已有程序、参数和数据保留，空对拍栏沿用原语言和预期。标程有误时可提出修正。
- 需要确认题意时，逐项选择后点「生成改稿」。若题面只读，点「生成并复测草稿」，核对所选题意和修改后再采纳。采纳仅更新个人草稿，题面不变。
- 每次核对边界。手填正式点或已有生成器的参数足以说明覆盖时不重复补点。仅有样例和隐藏点统计不能证明已覆盖。没有空位时说明无法新增的项目，仍核对现有数据。
- 缺少材料时，点「让 AI 补全」，确认后只补缺项，再复测完整草稿。空输入由本机单独测试，重复的非法输入只测一次。新增边界点或自测数据命中隐藏数据检查时，整组剔除。自测不能全部剔除，其余建议仍须通过检查。
- 齐备且没有修改时，原稿进入本地验题队列。未完成必需项或复测失败不能采纳。核对新增程序、参数、答案推导及题面改动。同次生成的对拍正解、自拟答案和判题器自测均不能充当独立证据。仅靠 AI 补点时须人工核算。临时建议通常保留 24 小时。AI 服务不可用时不自动重发。
- 能定位失败原因时，点「让 AI 修复」，确认后从上轮临时稿继续。只发送可见材料、补充要求和失败类型，不发送原始报错或隐藏点位置。AI 新增输入重复时只提供该条的手填序号，原位换一组输入和答案。校验器有误时可单独提出修订。后台复测完整候选稿，确认采纳后写入。取消修复或服务中断时可以继续查看上轮建议。
- 若上轮建议受旧验题上限影响，点「复测并修复」。确认后先在本机复测，仍未通过时才按需请求一次 AI 修复。
- 「采纳到草稿」保存建议并在本地验题。「采纳题面和草稿」还会写入所列题面改动，只适用于未发布、未锁定、无提交且有权限编辑的题目。采纳前会重新核对权限、题目版本、草稿和原始测试数据。采纳不会自动替换正式数据、改动比赛或历史评测。

模型会收到题目文字、限制、判题规则来源、公开样例、测试点数量、题面检查结果，以及本人草稿中的标程、校验器、生成器、参数、错解和手填数据预览。按建议改稿还会发送本次题意选择与补充要求。原题隐藏点及答案、对拍正解源码、已有判题器源码与参数、草稿特判自测、其他人的草稿和选手提交均不发送。公开样例最多预览前 256 组，样例和手填数据每个文件最多预览 6000 字节。无可读正文或缩短预览后仍超过 220 KiB 时，AI 只检查能完整提供的材料，提示检查范围和风险，不生成改稿或判断是否需要特判。本机按原规则验证完整原稿。

复测使用完整文件和本次判题规则，先跑公开样例和草稿点，再跑隐藏点。未全量沿用时会另外核对原题数据。使用生成器、正解耗时达到时限的 90% 或慢解仅靠临界 CPU 超时达到预期时，还会在本地复核稳定性。

## 多解题与特判

- 只输出唯一最优值或指定字典序最小解时，通常沿用普通比较。允许任意可行构造、不同顺序或多种最优输出时，AI 按题意提出单文件 C++17 判题器。输出要求或误差范围不清时先澄清。已有比较器或参数保持不变。
- 每组自测包括合法输入、参考答案、另一份合法输出和错误输出。1 至 3 组自测中至少一组合法输出在普通比较下不同。本机验证两种合法输出和标程输出，拒绝错误、空白、无效或多余内容，再跑验题数据。自测不加入正式点。
- 采纳后在「草稿判题器」查看源码和自测。通过只代表本人的草稿通过，不能下载验题包、替换数据或自动安装到正式评测机。

管理员须独立复核可行性、最优性、数值范围、异常输入处理和资源使用，并补测未覆盖的正反例。判题器从标准输入读取待判输出，参数依次是输入文件路径、参考答案文件路径和反馈目录，接受退出 42，拒绝退出 43。

审核后把源码保存为 `checker.cpp`。在空的私有目录中使用以下固定 `build` 模板打包。按题号和版本换用未占用的文件名，ZIP 的基名就是可执行程序 ID。不要执行外来构建脚本或在主机直接运行判题器。

```sh
cat >build <<'BUILD'
#!/bin/sh
set -eu
exec /usr/bin/g++ -std=gnu++17 -O2 -pipe checker.cpp -o run
BUILD
chmod 755 build
python3 -I -m zipfile -c p123_v1.zip build checker.cpp
```

在评委后台 `/jury/executables/add` 选择「答案比较」上传。编辑题目，在「答案比较器」绑定新 ID。确认 Judgehost 隔离构建成功，复验正解、另一种合法输出和错解。原作者回到验题页点「改用正式规则」，确认移除草稿判题器后重新验题。

## 出题文件与发布清单

按[现行 ICPC 子集](https://icpc.io/problem-package-format/spec/legacy-icpc.html)整理交接材料时，前五项是最小要求。具体上传格式以目标评测系统为准。

| 文件或目录 | 准备内容 |
| --- | --- |
| `problem.yaml` | 题名、资源限制及来源等元信息 |
| `problem_statement/problem.<语言>.*` | 题意、输入输出、所有变量范围和总量限制 |
| `data/secret/` | 至少一对同名的 `.in` 输入与 `.ans` 答案 |
| `submissions/accepted/` | 至少一份通过全部测试的标程 |
| `input_validators/` | 至少一份输入校验器 |
| `data/sample/`、`attachments/` | 建议提供公开样例，按需附选手使用的文件 |
| `submissions/` 下的 `wrong_answer/`、`time_limit_exceeded/`、`run_time_error/` | 按预期判定保存典型错解、慢解或运行错误程序 |
| `output_validators/` | 普通题可用默认比较。多解、构造题按需提供自定义比较器，交互题还需专用交互程序 |

[2025-09 候选版](https://icpc.io/problem-package-format/spec/2025-09.html)使用 `statement/` 和 `output_validator/`，还列出 `generators/` 及复现说明、`data/invalid_input/`、`data/invalid_output/`、`data/valid_output/` 和题解 `solution/`。[版本说明](https://icpc.io/problem-package-format/)提醒出题人先确认目标系统支持的版本。本站与 [testlib](https://github.com/MikeMirzayanov/testlib) 以退出码 0 表示输入合法，按 ICPC 子集交付输入校验器时应适配为 42。

验题包沿用 [DOMjudge 9.0 题包格式](https://www.domjudge.org/docs/manual/9.0/problem-format.html)，含 `domjudge-problem.ini`、`problem.yaml`、`problem_statement/problem.*`、样例、正式数据和原附件。作者程序和特判构建脚本均不打包。需要本场验题时单独导入获授权的程序。

发布前逐项检查以下内容。

1. 对照题面核实边界、空集、重复值、溢出及多组数据总量限制。独立推导样例和小规模答案，再与标程对拍。
2. 核对校验器接受全部合法数据，拒绝越界和结构错误的输入。新生成的校验器会在本机先测试空输入和 1 至 3 组非法样例。自定义比较器另备应接受及应拒绝的输出，参见 [Polygon 校验器测试](https://codeforces.com/blog/entry/7979)。
3. 检查最小值、最大值、退化结构和极限规模，复跑相同生成参数核对输入。支持 testlib 范围统计的校验器会报告正式点命中上下界的变量数。参考 [Polygon 边界提示](https://codeforces.com/blog/entry/124884)，未命中时应核对约束和覆盖情况，本站不据此直接判失败。
4. 确认所有正解通过，典型错解和慢解分别在正式点得到 WA 和 TLE。复核最慢正解、时间余量及内存峰值。打包后在目标比赛中重新验题，确认判定符合预期再发布。

## 修改样例与测试数据

- 保存题面时会同时保存公开样例，验题自动带入这些样例。新增的手填数据均为正式点。旧草稿中标有「公开样例草稿」的数据仍会作为样例打包，确认应用后同步到原题。
- 在验题页展开「公开样例」即可修改、添加或移除样例。点「保存样例」会更新原题，保留页面上未保存的程序、生成参数和手填数据。点「取消」只撤销本次样例编辑。样例变动后需要重新验题。
- 验题页和「编辑题面」使用同一套样例。保存时同步更新题面中已关联或与公开文件逐组匹配的样例表。只改样例时，原 PDF 和外部嵌入页保持原样。比赛锁定后样例只读。
- 旧版在线题面没有样例文件时，能识别的成对手写样例会在保存时生成文件。内容相同的样例只显示一次，额外说明和未识别的内容保留在「数据范围与提示」。
- 「按当前草稿重建」会重新处理手填和生成的数据，并保留题面已关联的公开样例。若要新增数据，请先核对沿用范围，避免把上次生成的测试点再算一遍。
- 在「测试数据」同时选择同名的 `.in` 和 `.out` 或 `.ans` 文件，可一次选多组。默认追加为正式点，公开示例需选择「公开样例」。点「核对数据」检查数量，确认后追加到末尾。
- 需要替换全部测试数据时，单独选择 ZIP，公开样例放在 `sample` 目录，正式点放在 `secret` 目录。核对后再确认替换。
- 勾选一个或多个测试点，点「删除所选」核对编号。确认后成对移除输入和答案，其余测试点依次编号。替换或删除前都可下载原数据。

每个账号在每道题上有一份私有草稿。修改草稿时，上次验题详情会保留，下载和应用暂时停用。确认开始验题后自动保存草稿。取消排队或运行时保留草稿。多个标签页同时修改时，旧版本不能覆盖新版本。题面、限制、数据或附件改变后需要重新验题。

## 配题、验题与发布

1. 评委在「比赛 → 新建比赛」填写赛程。可直接新建题目、导入题面和数据，或从题库选题后点「保存并检查」。同一道题关联多场草稿时，替换数据前会列出影响范围。在比赛内编辑共享题、受保护的题或已有提交的题时，只能修改本场题号和气球颜色。比赛锁定或归档后，题库中的时间和内存限制也会锁定。修改期间关联关系变化，请刷新后重新核对。
2. 从题单的「待处理」查看缺项，按行进入题面、验题或测试数据。交接时由作者提供获授权的验题程序。题目因本场提交锁定后，个人作者仍可取回自己的程序，比赛期间暂停下载。
3. 管理员须关联验题队伍。从本场题单点「导入验题程序」，核对场次和题名。使用验题包时保留原文件名和题名，把获授权的标程和错解分别放在包内的 `submissions/accepted/` 和 `submissions/wrong_answer/`，再导入。整包更新会替换题面与测试数据。验题程序按本场入队，回到原题行后点「刷新检查」查看判定。
4. 已判定的数据或评测设置发生实质变化时，管理员可从「去重判」核对并重判本场本题的过期提交。判定不符合预期时，先检查程序和数据。修复以后再检查题单。
5. 点「检查发布」，核对比赛名、组别、北京时间、题数及验题情况，再点「确认发布」。训练赛如有允许跳过的提醒，需单独勾选确认。积分赛不能跳过。旧页面无法覆盖新赛程或沿用旧确认。

删除比赛草稿会解除配题关系，并删除本场评测机验题记录。题库题目、测试数据和每个人的验题草稿都会保留。

## 程序与数据

- 支持默认运行器的通过制题。默认文本比较忽略 ASCII 大小写和空白差异。配置了区分大小写、浮点容差或自定义比较器时，使用题目绑定的比较器和参数。比较器须为不超过 128 KiB 的单个 C++ 源文件，另行隔离编译，不执行题包内的构建脚本。交互题仍需在原评测环境中验证。
- 支持 C++17、C++23、Python 3。每份源码最多 128 KiB，整个草稿最多 4 MiB。C++ 可以包含 [testlib.h](https://github.com/MikeMirzayanov/testlib)。没有用户可填写的 shell 命令。
- 生成器每行参数生成一个正式点。比如填两行 `1 100` 和 `2 1000`，分别运行两次。每次按空白拆分为命令行参数，原行也写入标准输入。无参数时仍能试运行一次，AI 可建议补上参数。每次将完整的标准输出作为一组输入。
- 校验器从标准输入读取完整测试点，以退出码 0 表示合法。标程和对拍程序从标准输入读取数据，向标准输出写答案。
- 可以添加最多 5 个对拍程序。正解要求全部通过，错解必须至少在一个正式点得到 WA，慢解必须至少在一个正式点得到 TLE。编译失败、运行错误和输出超限不能代替预期的 WA。
- 每题测试数据累计最多 256 MiB。「测试数据」页可分批追加至 256 组。验题页新增数据后样例和正式点合计最多 100 组，至少有一个正式点。新输入要求非空、无重复，使用 UTF-8 文本。
- 手动上传和普通验题包单文件最多 8 MiB，每批合计最多 32 MiB，导入包与普通验题包压缩后限 8 MiB。
- 标程和对拍程序按题目设置限制输出，验题环境最高支持 64 MiB。原题逐点读取，单个原输入最多 32 MiB，原答案最多 64 MiB。生成器每个输入最多 8 MiB，新增输入与答案每批合计最多 64 MiB。超出普通包范围时只保存新增正式点，增量包含 ZIP 开销最多 65 MiB，须另行确认才会追加。
- 写入和备份还原时，数据库单次传输上限为 128 MiB。每个正式点的输入和答案存为一行，草稿、报告和验题包合存一行。换行等字符转义后超限时保留报告，请缩小对应数据后再验题。
- 有特殊比较规则或超出整包上限时，保留验题报告，不能下载验题包或整包替换。完整沿用原题时可单独保存新增正式点供确认追加，原数据不占本批增量额度。
- 本站只在原账号重新导入当前保存且字节完全相同的验题包时保留原附件和可编辑题面。其他上传包按外部题包处理。
- 后台使用独立隔离进程，Python 使用 CPython。耗时和内存供出题时参考。验题、AI 检查和 QOJ 造题在正式赛期间暂停，推迟开赛时仍可用。验题和 QOJ 队列在赛后恢复。验题不产生参赛记录，不计入正式榜单，也不替代赛前检查中的原生 Judgehost 判定。

## 校内服务器安装

先按[迁移指南](../MIGRATION.md)验证数据库和 DOMserver 备份，使用 `scripts/backup-db.sh` 更新本机 `/usr/local/sbin/xmu-judge-backup`。备份和还原客户端均使用 `--max-allowed-packet=128M`。在仓库根目录以 `xmu` 身份操作。旧库的 `xmu_problem_build.package` 若为 `MEDIUMBLOB`，即使执行过旧版脚本也要重跑。回退扩展时保留 `LONGBLOB`。表内含未公开程序、测试数据及题包，按题库备份的权限管理。

```bash
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/build.sql
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/private_submission.sql
```

编译环境需有 `/usr/bin/g++` 和 `/usr/bin/python3`。安装固定版本的 testlib 头文件和独立的 systemd 单元。套接字只允许验题工作进程的账号访问。每次编译和该程序的多次运行共用独立的动态用户、临时目录和资源限额，无外网。不要在 Web 进程中直接执行作者代码。

升级时同步安装 `sandbox.py` 和 `xmu-judge-build-run@.service`，再执行 `sudo systemctl daemon-reload`。沙箱使用挂载在 `/srv` 的 256 MiB 内存盘。临时文件请使用 `TMPDIR`，避免写死 `/tmp`。

```bash
(
  set -eu
  kit=$(mktemp -d)
  trap 'rm -f "$kit/testlib.h" && rmdir "$kit"' EXIT
  curl -fsSL https://raw.githubusercontent.com/MikeMirzayanov/testlib/68f9f300b6abebec82d2a68d8ca04394f2664fb6/testlib.h -o "$kit/testlib.h"
  echo "70f74c570f2b45d63086ae6e4c41bbb5c5ffd4428cba9914bbc0396d29be10d8  $kit/testlib.h" | sha256sum --check
  sudo install -D -m0644 "$kit/testlib.h" /usr/local/share/xmu-judge-build/testlib.h
  sudo install -D -m0644 scripts/build/sandbox.py /usr/local/libexec/xmu-judge-build-run.py
  sudo install -m0644 scripts/build/xmu-judge-build*.service scripts/build/xmu-judge-build*.socket /etc/systemd/system/
  sudo systemctl daemon-reload
)
```

按迁移指南更新扩展并重载 PHP 后，启用验题服务。更新验题 PHP 代码时，在没有验题运行时单独重启 `xmu-judge-build.service`。这不会重启正式评测机。

```bash
sudo systemctl enable --now xmu-judge-build-run.socket xmu-judge-build.service
systemctl is-active xmu-judge-build-run.socket xmu-judge-build.service
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge \
  -e "SELECT IS_USED_LOCK('xmu_build_worker') IS NOT NULL AS worker_ready"
```

本地验题工作进程逐个处理任务。不同题目的 AI 检查可分别交接到验题队列。单次验题预算 8 分钟，在运行步骤间检查取消与赛程。进程重启会重新领取中断的任务。服务离线时可取消排队。回退时停用这两个新增单元，恢复上个版本的扩展和编译缓存并重载 PHP。保留 `xmu_problem_build` 表与已应用的数据，避免覆盖后续提交。

### 配置 AI 检查

先核对并备份数据库和运行目录，确认验题已启用。`scripts/assist.sql` 同时创建任务表 `xmu_problem_assist` 和接口配置表 `xmu_assist_config`。普通用户使用各自配置的公网 HTTPS API；`admin` 和 `chzhc` 可使用本机 `/usr/local/bin/codex`（需已登录且支持指定模型，也可通过环境变量 `XMU_ASSIST_CODEX_USERS` 调整）。不要把登录文件或用户密钥复制到仓库、Web 目录或公开日志。

```bash
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/assist.sql
sudo install -D -m0644 scripts/build/assist.py /usr/local/libexec/xmu-judge-assist.py
sudo install -m0644 scripts/build/xmu-judge-assist*.service scripts/build/xmu-judge-assist*.socket /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now xmu-judge-assist-model.socket xmu-judge-assist-models.socket xmu-judge-assist.service
systemctl is-active xmu-judge-assist-model.socket xmu-judge-assist-models.socket xmu-judge-assist.service
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge \
  -e "SELECT IS_USED_LOCK('xmu_assist_worker') IS NOT NULL AS worker_ready"
```

独立工作进程负责读取当前题目和复测。模型进程只读挂载登录文件，每次请求使用新的临时目录，禁用工具、插件和网络搜索。单次模型等待上限 4 分钟，一项检查预算 15 分钟。更新提示词或沙箱时，将 `scripts/build/assist.py` 和 `scripts/build/sandbox.py` 分别同步到 `/usr/local/libexec/xmu-judge-assist.py` 和 `/usr/local/libexec/xmu-judge-build-run.py`。更新 PHP 扩展后，在队列空闲时重启受影响的 `xmu-judge-assist.service` 和 `xmu-judge-build.service`。停用时先核对并取消未结束的任务，再执行 `sudo systemctl disable --now xmu-judge-assist.service xmu-judge-assist-model.socket`。回退时保留 `xmu_problem_assist` 表，临时稿与其他出题资料按相同权限管理。

## 隔离验证

先设置独立的 `XMU_BASE`、`XMU_PORT=54982` 和隔离沙箱的 `XMU_BUILD_SOCKET`，在仓库根目录执行 `source scripts/env.sh`。在隔离库执行 `scripts/build.sql`、`scripts/private_submission.sql` 和 `scripts/assist.sql`，在预览实例 webapp 目录另行启动 `php bin/console xmu:build:work`。Windows 和 WSL 预览不会自动启用验题服务。

运行 `php tests/problem_trial.php`、`php tests/problem_review.php`、`php tests/review_counterexample.php`、`php tests/review_repair.php`、`php tests/review_privacy.php`、`php tests/review_statement.php "$SERVER/webapp"`、`php tests/assist_approval.php`、`php tests/problem_preservation.php "$SERVER/webapp"` 和 `python3 -IB tests/trial_diagnostics.py`。其中 `review_repair.php` 覆盖自动补全、判题依据、已有程序保护和边界复核，`problem_trial.php` 验证判题器正反例、非法输入与边界统计。

`problem_preservation.php` 使用临时表核对旧标识复位、重检回滚、补点追加和跨场保护。`problem_trial.php` 还核对生成点复用、边界和错解命中、增量切换。`trial_comparators.py` 验证原比较器、大题的补点入口，以及整包下载和替换限制。

浏览器回归使用 Playwright 和 Chromium。以下测试只在隔离站运行，默认启动临时 AI 工作进程和本机模拟模型，结束时自动退出。测试前确认预览库没有其他 AI 工作进程。

用 `php tests/review_repair.php` 离线检查旧版暂停建议恢复、定向替换手填点、保留校验器反例、敏感诊断过滤和只读限制。

```bash
python3 -B tests/problem_build.py --isolated-url http://127.0.0.1:54982 --username xmu-solo
python3 -B tests/trial_comparators.py --isolated-url http://127.0.0.1:54982 --username admin
python3 -B tests/trial_assist.py --isolated-url http://127.0.0.1:54982 --username admin
```

仅在明确需要调用真实模型时，先用独立的 `XMU_ASSIST_SOCKET` 启动 `php bin/console xmu:assist:work`，再以 `XMU_ASSIST_TEST_MODEL=1` 运行 `tests/trial_assist.py`。这会消耗模型额度。用个人出题人参数运行 `tests/testdata.py`，验证追加、样例同步、删除与取消。

用 `php tests/statement_isolation.php "$SERVER/webapp"` 检查题面渲染和原文响应，用 `php tests/problem_download.php "$SERVER/webapp"` 验证样例及测试数据包完整性与异常清理。

用隔离站的办赛账号运行 `python3 -B tests/contest_draft.py --isolated-url http://127.0.0.1:54982 --username qa-jury`。测试会创建一场草稿，导入一道合成题并验证私人验题草稿，验证旧标签页不能覆盖、发布或删除更新后的草稿。删除本次新建的草稿后，再比对保留下来的测试数据与程序。用相同参数运行 `tests/contest_problem_lock.py`，验证跨场次复用、锁定后限制和本场题号修改。
