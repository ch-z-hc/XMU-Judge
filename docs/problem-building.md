# 题库验题

## 出一道题

1. 从「题库 → 添加题目 → 新建题目」填写标题、时间、内存和题面。公开样例按输入和输出成对填写，直接出现在题面中。需要解释样例时写在「数据范围与提示」。预览后点「保存并验题」，也可以「只保存」。评委从比赛草稿新建题目时，保存后会自动配题并分配题号和颜色。
2. 进入「验题」查看题面检查，点「编辑题面」修改后可直接保存并返回。粘贴或导入标程，按需沿用旧数据、手填正式点或使用生成器。手填答案留空时由标程生成，已有答案会与标程输出核对。
3. 需要时添加输入校验器和对拍程序。点「开始验题」或「生成并验题」。先看结果摘要，再点测试点查看输入、答案、实际输出、用时和内存。长输出只预览开头，出现 WA 时会另列第一处差异。验题失败且有异常点时，表格会展开首个异常点。勾选「只看异常点」可以隐藏其他点，符合预期的 WA 和 TLE 不算异常。
4. 回到题库、题目详情或比赛草稿，可在题名旁查看自己最近一次验题的结果。全量沿用原数据且没有增补时，显示「验题通过」。使用了自选数据时，显示「草稿通过」，应用后才显示「验题通过」。题面、限制、测试点、附件或比较器有变化时，旧结果标为「需重新验题」。个人验题不计入本场评测机验题。
5. 验题符合预期后，在「验题结果」中点「下载验题包」。点「应用到题目」会分别列出新旧样例数和正式点数，确认后才替换数据。已有提交、已发布、已锁定或绑定积分赛的题目不能在验题页替换数据。程序保留在个人草稿中，比赛仍需单独核对「本场评测机验题」。

## 管理员的 AI 检查

在题目详情页点击「验题」。底部「AI 检查」只对本人登录的管理员开放，普通评委和作者仍可按原权限手动验题。打开页面或取消确认不会调用模型。

可在不同题目上分别发起检查。全站最多同时检查 2 道题，其余按提交顺序排队。同一账号对同一道题只能有一项进行中的检查，取消一题不影响其他题目。

1. 按需填写程序，已有测试点默认全部沿用。点击「AI 检查」并确认，后台通过本机 Codex 调用 OpenAI 的 GPT-6.3 Astra。每轮使用本机账号额度，一次检查最多 8 轮、总计 15 分钟。正式比赛期间暂停检查。
2. 模型可见本题的文字题面、限制、比较配置、公开样例、测试点数量、当前管理员的标程、校验器、生成器、参数、错解、手填数据预览和脱敏诊断。原有对拍正解的源码、原题隐藏点的输入与答案、比较器源码和原始判语只留在本机。公开样例最多预览前 256 组，样例和手填数据每个文件最多预览 6000 字节。请求较大时会缩短预览并标记截断，复测仍用完整文件。缩短后仍超过 220 KiB 时停止发送。不会读取选手提交、身份信息、其他题或其他作者的草稿。
3. 后台用原比较器复测临时草稿。每份程序先跑公开样例和草稿点，再跑原题隐藏点。前两者可以提供实际输出与答案的差异，隐藏点只返回判定、位置和资源用量等诊断。比较器的中英文判语仅转换为固定错误类别。若没有沿用全部原数据，还会用原数据复核标程、校验器和对拍程序。正解必须全过，错解须在草稿正式点命中预期判定。使用生成器、正解用时达到时限的 90% 或慢解仅靠临界 CPU 超时命中预期时，会再次运行并核对生成输入。
4. 对拍程序始终只读。已有校验器和生成器只有在自身编译失败时才允许修复，原有参数只能追加。AI 新写的校验器拒绝生成数据时，可修正自己写的校验器或生成器，每轮只改一项。构造失败或校验不通过的新增参数可以撤回重试。AI 补点与标程冲突且没有独立答案时，系统会保留反例，允许按题意重新核算一次。若已有独立答案、冲突持续或结果不稳定，则暂停并显示原因和本轮的分歧说明。建议命中隐藏数据特征时会拒收该轮，重试不带入被拒内容。常见边界值无法用于判断泄露。模型或验题服务异常会停止本次检查。
5. 题面等价格式可以直接修正。题意有歧义时，先选改句再点「生成改稿」。选填内容只用于指定代码实现或插句位置。系统只允许在对应分栏插入选定句子，保留其他定义、样例与代码。只读题面可复制改句。题意仍待确认、复测失败或可写题面仍有提醒时不能采纳。满足条件后会自动展开差异。原题正式点或已有手填答案可用于核对标程。仅与原有正解一致时须核对程序是否独立。所有新增答案、题意修改、校验器、生成器和参数变更都须人工核对。只读题面的排版提醒不阻止采纳程序。
6. 「采纳到草稿」保存自己的验题草稿并再跑一次常规验题。「采纳题面和草稿」还会写入所列正文修改，仅适用于有编辑权限、未发布、未锁定、无提交且可无损还原的在线题面。采纳前会核对权限、题目、限制、比较器、原始测试文件和草稿。版本冲突后请刷新并重新检查。旧规则生成的建议也须重查。采纳不会自动替换原数据或修改比赛与历史评测，应用数据、赛前验题和发布仍需分别确认。
7. 点「收起」返回普通验题。刷新页面后，如果检查时的原始输入还没保存，可先「恢复检查时的输入」，再查看差异。运行中可以取消，结束后可以放弃，两者都保留原题和原验题草稿。临时建议由工作进程定期清除，通常保留 24 小时。已在运行的任务中断后不会自动重发模型请求。检查通过不能保证题意或算法一定正确，仍需出题人核对边界和赛前验题。

## 修改样例与测试数据

- 保存题面时会同时保存公开样例，验题自动带入这些样例。新增的手填数据均为正式点。旧草稿中标有「公开样例草稿」的数据仍会作为样例打包，确认应用后同步到原题。
- 在验题页展开「公开样例」即可修改、添加或移除样例。点「保存样例」会更新原题，保留页面上未保存的程序、生成参数和手填数据。点「取消」只撤销本次样例编辑。样例变动后需要重新验题。
- 验题页和「编辑题面」使用同一套样例。保存时同步更新题面中已关联或与公开文件逐组匹配的样例表。只改样例时，原 PDF 和外部嵌入页保持原样。比赛锁定后样例只读。
- 旧版在线题面没有样例文件时，能识别的成对手写样例会在保存时生成文件。内容相同的样例只显示一次，额外说明和未识别的内容保留在「数据范围与提示」。
- 「按当前草稿重建」会重新处理手填和生成的数据，并保留题面已关联的公开样例。若要新增数据，请先核对沿用范围，避免把上次生成的测试点再算一遍。
- 在「测试数据」同时选择同名的 `.in` 和 `.out` 或 `.ans` 文件，可一次选多组。默认追加为正式点，公开示例需选择「公开样例」。点「核对数据」检查数量，确认后追加到末尾。
- 需要替换全部测试数据时，单独选择 ZIP，公开样例放在 `sample` 目录，正式点放在 `secret` 目录。核对后再确认替换。
- 勾选一个或多个测试点，点「删除所选」核对编号。确认后成对移除输入和答案，其余测试点依次编号。替换或删除前都可下载原数据。

每个账号在每道题上有一份私有草稿。修改草稿时，上次验题详情会保留，下载和应用暂时停用。主动保存或发起验题会更新草稿。取消排队或运行时保留草稿。多个标签页同时修改时，旧版本不能覆盖新版本。题面、限制、数据或附件改变后需要重新验题。

## 配题、验题与发布

1. 评委在「比赛 → 新建比赛」填写赛程。可直接新建题目、导入题面和数据，或从题库选题后点「保存并检查」。同一道题关联多场草稿时，替换数据前会列出影响范围。在比赛内编辑共享题、受保护的题或已有提交的题时，只能修改本场题号和气球颜色。比赛锁定或归档后，题库中的时间和内存限制也会锁定。修改期间关联关系变化，请刷新后重新核对。
2. 从题单的「待处理」查看缺项，按行进入题面、验题或测试数据。验题包不含程序。交接时作者可从验题页复制自己的程序，决定哪些交给管理员验题。题目因本场提交锁定后，个人作者仍可取回自己的程序，比赛期间暂停下载。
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
- 下载的是 [DOMjudge 题包](https://www.domjudge.org/docs/manual/9.0/problem-format.html)，含题面、限制、样例、正式数据和原题附件。生成器、校验器、标程及对拍源码只保存在作者私有草稿中。本站只在原账号重新导入当前保存且字节完全相同的验题包时保留原附件和可编辑题面。其他上传包按外部题包处理。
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

工作进程每次只处理一个任务，同一账号最多排队或运行一个任务。单次验题预算 8 分钟，在运行步骤间检查取消与赛程。进程重启会重新领取中断的任务。服务离线时可以保存草稿或取消排队。回退时停用这两个新增单元，恢复上个版本的扩展和编译缓存并重载 PHP。保留 `xmu_problem_build` 表与已应用的数据，避免覆盖后续提交。

### 按需启用 AI 检查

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

独立工作进程负责读取当前题目和复测。模型进程只读挂载登录文件，每次请求使用新的临时目录，禁用工具、插件和网络搜索。每轮模型等待上限 4 分钟，一项检查预算 15 分钟。更新提示词或沙箱时，将 `scripts/build/assist.py` 和 `scripts/build/sandbox.py` 分别同步到 `/usr/local/libexec/xmu-judge-assist.py` 和 `/usr/local/libexec/xmu-judge-build-run.py`。更新 PHP 扩展后，在队列空闲时重启受影响的 `xmu-judge-assist.service` 和 `xmu-judge-build.service`。停用时先核对并取消未结束的任务，再执行 `sudo systemctl disable --now xmu-judge-assist.service xmu-judge-assist-model.socket`。回退时保留 `xmu_problem_assist` 表，临时稿与其他出题资料按相同权限管理。

## 隔离验证

在独立预览库执行 `scripts/build.sql` 并安装扩展。使用独立的隔离运行套接字，在预览实例的 webapp 目录运行 `XMU_BUILD_SOCKET=/run/xmu-build-preview.sock php bin/console xmu:build:work`。Windows 和 WSL 预览不会自动启用验题服务。

在项目根目录运行 `php tests/problem_trial.php`、`php tests/problem_review.php`、`php tests/review_counterexample.php`、`php tests/review_repair.php`、`php tests/review_privacy.php`、`php tests/review_statement.php "$SERVER/webapp"`、`php tests/assist_approval.php` 和 `python3 -IB tests/trial_diagnostics.py`。准备好 Playwright 和 Chromium 后运行 `python3 -B tests/problem_build.py --isolated-url http://127.0.0.1:54982 --username xmu-solo`，按提示输入测试账号密码。测试会在隔离库新建私有题并校验导入、写入、取消与旧版本拒绝。用相同参数运行 `tests/testdata.py`，验证多组文件追加、样例同步、取消删除和批量删除。不要指向线上。

在专用隔离实例加载 `scripts/env.sh` 后，使用隔离站管理员运行 `python3 -B tests/trial_comparators.py --isolated-url http://127.0.0.1:54982 --username admin`。如需测试真实模型，先在隔离库执行 `scripts/assist.sql`，另用独立的模型和验题套接字启动 `XMU_ASSIST_SOCKET=/run/xmu-assist-preview.sock XMU_BUILD_SOCKET=/run/xmu-build-preview.sock php bin/console xmu:assist:work`。之后执行 `XMU_ASSIST_TEST_MODEL=1 python3 -B tests/trial_assist.py --isolated-url http://127.0.0.1:54982 --username admin`。后者消耗模型额度，只检查当次创建的合成题，覆盖取消、核对差异、修改后禁用采纳和采纳后验题。

用 `php tests/statement_isolation.php "$SERVER/webapp"` 检查题面渲染和原文响应，用 `php tests/problem_download.php "$SERVER/webapp"` 验证样例及测试数据包完整性与异常清理。

用隔离站的办赛账号运行 `python3 -B tests/contest_draft.py --isolated-url http://127.0.0.1:54982 --username qa-jury`。测试会创建一场草稿，导入一道合成题并保存私人验题草稿，验证旧标签页不能覆盖、发布或删除更新后的草稿。删除本次新建的草稿后，再比对保留下来的测试数据与程序。用相同参数运行 `tests/contest_problem_lock.py`，验证跨场次复用、锁定后限制和本场题号修改。
