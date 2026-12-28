# 题库验题

## 出一道题

1. 从「题库 → 添加题目 → 新建题目」填写标题、时间、内存和题面。公开样例按输入和输出成对填写，直接出现在题面中。需要解释样例时写在「数据范围与提示」。预览后点「保存并验题」，也可以「只保存」。评委从比赛草稿新建题目时，保存后会自动配题并分配题号和颜色。
2. 进入「验题」查看题面检查，点「编辑题面」修改后可直接保存并返回。可粘贴或导入标程，按需沿用旧数据、手填正式点或使用生成器。手填答案留空时由标程生成，已有答案会与标程输出核对。
3. 需要时添加输入校验器和对拍程序。点「开始验题」。先看结果摘要，再点测试点查看输入、答案、实际输出、用时和内存。长输出只预览开头，出现 WA 时会另列第一处差异。验题失败且有异常点时，表格会展开首个异常点。勾选「只看异常点」可以隐藏其他点，符合预期的 WA 和 TLE 不算异常。
4. 题库在「验题」列用绿勾标出已通过的题目，题目详情和比赛草稿显示本人最近一次验题的结果。全量沿用原数据且没有增补时，显示「验题通过」。使用了自选数据时，显示「草稿通过」，应用后才显示「验题通过」。题面、限制、测试点、附件或比较器有变化时，旧结果标为「需重新验题」。个人验题不计入本场评测机验题。
5. 验题符合预期后，在「验题结果」的「下载」中选择「验题包」。点「应用到题目」会分别列出新旧样例数和正式点数，确认后才替换数据。已有提交、已发布、已锁定或绑定积分赛的题目不能在验题页替换数据。程序保留在个人草稿中，比赛仍需单独核对「本场评测机验题」。

## AI 检查与验题

管理员、个人出题人和检查本人可编辑题目的评委点击「开始验题」后，先确认发送给 OpenAI 的内容。每次确认仅授权一次 AI 检查，使用本机 Codex 额度。再次验题或补充要求生成改稿时需重新确认。打开页面、取消确认、查看结果和采纳均不会调用模型。非作者的普通评委保留原有本地验题权限，不能向模型发送他人的题目。

- 确认后保存本次输入。后台先做 AI 检查，再自动验题，关掉页面仍会继续。不同题目可分别发起，全站最多同时检查 4 道题，其余按提交顺序排队。同一账号对同一道题只能有一项检查。可单独取消，已保存的输入仍然保留。
- 没有修改时，原稿进入本地验题队列。有修改时，先在临时稿上复测。缺标程时可由 AI 补全，仍无可用标程时会提示补充。建议越权或触及隐藏数据保护时会拒收，有可用原稿就按原稿验题。AI 服务不可用时停止检查，不自动重发。
- 题面可读时，确认框默认勾选缺少的输入校验器。没有正式点且容量允许时，还会预选生成器和边界数据。已填参数且容量足够时，预选生成器并沿用参数。展开后可以取消或另选对拍正解、典型错解。已有程序、参数和测试点保留，空对拍栏沿用原语言和预期。只做检查或仅补校验器时，AI 仍可提出标程修正。涉及题意时，先选定改句再点「生成改稿」。
- 核对新增程序、参数、答案推导及题面改动。AI 新写的另一份正解和自拟答案不能作为独立依据。缺少可核对的答案时，可填写正式点答案、提供另一份正解或选择生成边界数据并人工核算。生成不全时会列出缺项，复测失败的改稿不可采纳。临时建议通常保留 24 小时。
- 「采纳到草稿」保存建议并在本地验题。「采纳题面和草稿」还会写入所列题面改动，只适用于未发布、未锁定、无提交且有权限编辑的题目。采纳前会重新核对权限、题目版本、草稿和原始测试数据。采纳不会自动替换正式数据、改动比赛或历史评测。

模型会收到题目文字、限制与比较配置、公开样例、测试点数量、题面检查结果，以及本人草稿中的标程、校验器、生成器、参数、错解和手填数据预览。按建议改稿还会发送本次选项与补充要求。原题隐藏点的输入和答案、对拍正解的源码、比较器源码、其他人的草稿和选手提交均不发送。公开样例最多预览前 256 组，样例和手填数据每个文件最多预览 6000 字节。无可读正文或缩短预览后仍超过 220 KiB 时，AI 只检查能放入请求的可读材料，提示检查范围和发现的风险。此时不发送 PDF 或部分源码，也不生成改稿。本机仍使用完整原稿验题。

复测使用完整文件和原比较器，先跑公开样例和草稿点，再跑隐藏点。未全量沿用时会另外核对原题数据。使用生成器、正解耗时达到时限的 90% 或慢解仅靠临界 CPU 超时达到预期时，还会在本地复核稳定性。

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

本站分开下载两份 ZIP，避免将作者源码放入题包。

- 「验题包」沿用 [DOMjudge 9.0 题包格式](https://www.domjudge.org/docs/manual/9.0/problem-format.html)，含 `domjudge-problem.ini`、`problem.yaml`、`problem_statement/problem.*`、样例、正式数据和原附件。需要本场验题时单独导入获授权的程序。
- 「出题文件」只导出本人已保存的草稿材料，含标程、生成器、`generator-args.txt`、校验器、对拍程序及注明语言和预期判定的 `README.txt`。手填正式点放在 `manual/`，没填答案的点只有 `.in`。原题隐藏点、临时建议、校验器自测反例均不导出。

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
2. 从题单的「待处理」查看缺项，按行进入题面、验题或测试数据。交接时作者从「出题文件」中选取授权给管理员验题的程序。题目因本场提交锁定后，个人作者仍可取回自己的程序，比赛期间暂停下载。
3. 管理员须关联验题队伍。从本场题单点「导入验题程序」，核对场次和题名。使用验题包时保留原文件名和题名，把获授权的标程和错解分别放在包内的 `submissions/accepted/` 和 `submissions/wrong_answer/`，再导入。整包更新会替换题面与测试数据。验题程序按本场入队，回到原题行后点「刷新检查」查看判定。
4. 已判定的数据或评测设置发生实质变化时，管理员可从「去重判」核对并重判本场本题的过期提交。判定不符合预期时，先检查程序和数据。修复以后再检查题单。
5. 点「检查发布」，核对比赛名、组别、北京时间、题数及验题情况，再点「确认发布」。训练赛如有允许跳过的提醒，需单独勾选确认。积分赛不能跳过。旧页面无法覆盖新赛程或沿用旧确认。

删除比赛草稿会解除配题关系，并删除本场评测机验题记录。题库题目、测试数据和每个人的验题草稿都会保留。

## 程序与数据

- 支持默认运行器的通过制题。默认文本比较忽略 ASCII 大小写和空白差异。配置了区分大小写、浮点容差或自定义比较器时，使用题目绑定的比较器和参数。比较器须为不超过 128 KiB 的单个 C++ 源文件，另行隔离编译，不执行题包内的构建脚本。交互题仍需在原评测环境中验证。
- 支持 C++17、C++23、Python 3。每份源码最多 128 KiB，整个草稿最多 4 MiB。C++ 可以包含 [testlib.h](https://github.com/MikeMirzayanov/testlib)。没有用户可填写的 shell 命令。
- 生成器每行参数生成一个正式点。比如填两行 `1 100` 和 `2 1000`，分别运行两次。每次按空白拆分为命令行参数，原行也写入标准输入。填了生成器但没有参数时运行一次。每次将完整的标准输出作为一组输入。
- 校验器从标准输入读取完整测试点，以退出码 0 表示合法。标程和对拍程序从标准输入读取数据，向标准输出写答案。
- 可以添加最多 5 个对拍程序。正解要求全部通过，错解必须至少在一个正式点得到 WA，慢解必须至少在一个正式点得到 TLE。编译失败、运行错误和输出超限不能代替预期的 WA。
- 生成题包时，样例和正式点合计最多 100 个，至少有一个正式点。输入要求非空、无重复，使用 UTF-8 文本。单文件最多 8 MiB，解压后合计最多 32 MiB，题包最多 8 MiB。
- 有特殊比较规则或原数据超过文件、数量或总量限制时，仅生成报告，不能下载题包或写回。逐点读取原数据，单个原输入最多 32 MiB，答案和程序输出各最多 8 MiB。题目输出限制更低时以题目限制为准。
- 「下载」中的「验题包」包含题面、限制、样例、正式数据和原题附件。需要本人的程序源码时选择「出题文件」。本站只在原账号重新导入当前保存且字节完全相同的验题包时保留原附件和可编辑题面。其他上传包按外部题包处理。
- 后台使用独立隔离进程，Python 使用 CPython。耗时和内存供出题时参考。验题、AI 检查和 QOJ 造题在正式赛期间暂停，推迟开赛时仍可用。验题和 QOJ 队列在赛后恢复。验题不产生参赛记录，不计入正式榜单，也不替代赛前检查中的原生 Judgehost 判定。

## 校内服务器安装

先按[迁移指南](../MIGRATION.md)验证数据库和 DOMserver 备份。在仓库根目录以 `xmu` 身份操作。使用本站的 MariaDB 本机套接字。执行过迁移指南中的 `scripts/build.sql` 后可以跳过建表步骤。表内含未公开程序、测试数据及题包，按题库备份的权限管理。

```bash
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/build.sql
```

编译环境需有 `/usr/bin/g++` 和 `/usr/bin/python3`。安装固定版本的 testlib 头文件和独立的 systemd 单元。套接字只允许验题工作进程的账号访问。每次编译和该程序的多次运行共用独立的动态用户、临时目录和资源限额，无外网。不要在 Web 进程中直接执行作者代码。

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

先核对并备份数据库和运行目录，确认验题已启用。此项仅适用于管理员已授权使用本机 Codex 账号的服务器。要求 `/usr/local/bin/codex` 支持指定模型、当前账号已登录、允许模型服务通过本机回环网络访问配置好的模型服务。不要把登录文件复制到仓库、Web 目录或数据库。

```bash
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/assist.sql
sudo install -D -m0644 scripts/build/assist.py /usr/local/libexec/xmu-judge-assist.py
sudo install -m0644 scripts/build/xmu-judge-assist*.service scripts/build/xmu-judge-assist*.socket /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now xmu-judge-assist-model.socket xmu-judge-assist.service
systemctl is-active xmu-judge-assist-model.socket xmu-judge-assist.service
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge \
  -e "SELECT IS_USED_LOCK('xmu_assist_worker') IS NOT NULL AS worker_ready"
```

独立工作进程负责读取当前题目和复测。模型进程只读挂载登录文件，每次请求使用新的临时目录，禁用工具、插件和网络搜索。单次模型等待上限 4 分钟，一项检查预算 15 分钟。更新提示词或沙箱时，将 `scripts/build/assist.py` 和 `scripts/build/sandbox.py` 分别同步到 `/usr/local/libexec/xmu-judge-assist.py` 和 `/usr/local/libexec/xmu-judge-build-run.py`。更新 PHP 扩展后，在队列空闲时重启受影响的 `xmu-judge-assist.service` 和 `xmu-judge-build.service`。停用时先核对并取消未结束的任务，再执行 `sudo systemctl disable --now xmu-judge-assist.service xmu-judge-assist-model.socket`。回退时保留 `xmu_problem_assist` 表，临时稿与其他出题资料按相同权限管理。

## 隔离验证

先设置独立的 `XMU_BASE`、`XMU_PORT=54982` 和隔离沙箱的 `XMU_BUILD_SOCKET`，在仓库根目录执行 `source scripts/env.sh`。在隔离库执行 `scripts/build.sql` 和 `scripts/assist.sql`，在预览实例 webapp 目录另行启动 `php bin/console xmu:build:work`。Windows 和 WSL 预览不会自动启用验题服务。

运行 `php tests/problem_trial.php`、`php tests/problem_review.php`、`php tests/review_counterexample.php`、`php tests/review_repair.php`、`php tests/review_privacy.php`、`php tests/review_statement.php "$SERVER/webapp"`、`php tests/assist_approval.php`、`php tests/problem_preservation.php "$SERVER/webapp"` 和 `python3 -IB tests/trial_diagnostics.py`。其中 `review_repair.php` 联合验证单次生成、参数和对拍保护，`problem_trial.php` 检查非法样例与边界统计。

浏览器回归使用 Playwright 和 Chromium。以下测试只在隔离站运行，默认启动临时 AI 工作进程和本机模拟模型，结束时自动退出。测试前确认预览库没有其他 AI 工作进程。

```bash
python3 -B tests/problem_build.py --isolated-url http://127.0.0.1:54982 --username xmu-solo
python3 -B tests/trial_comparators.py --isolated-url http://127.0.0.1:54982 --username admin
python3 -B tests/trial_assist.py --isolated-url http://127.0.0.1:54982 --username admin
```

仅在明确需要调用真实模型时，先用独立的 `XMU_ASSIST_SOCKET` 启动 `php bin/console xmu:assist:work`，再以 `XMU_ASSIST_TEST_MODEL=1` 运行 `tests/trial_assist.py`。这会消耗模型额度。用个人出题人参数运行 `tests/testdata.py`，验证追加、样例同步、删除与取消。

用 `php tests/statement_isolation.php "$SERVER/webapp"` 检查题面渲染和原文响应，用 `php tests/problem_download.php "$SERVER/webapp"` 验证样例及测试数据包完整性与异常清理。

用隔离站的办赛账号运行 `python3 -B tests/contest_draft.py --isolated-url http://127.0.0.1:54982 --username qa-jury`。测试会创建一场草稿，导入一道合成题并验证私人验题草稿，验证旧标签页不能覆盖、发布或删除更新后的草稿。删除本次新建的草稿后，再比对保留下来的测试数据与程序。用相同参数运行 `tests/contest_problem_lock.py`，验证跨场次复用、锁定后限制和本场题号修改。
