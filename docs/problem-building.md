# 题库试判

## 出一道题

1. 从「题库 → 添加题目 → 新建题目」填写标题、时间、内存和题面。公开样例按输入和输出成对填写，直接出现在题面中。需要解释样例时写在「数据范围与提示」。预览后点「保存并试判」，也可以「只保存」。评委从比赛草稿新建题目时，保存后会自动配题并分配题号和颜色。
2. 进入「试判」查看题面检查，点「编辑题面」修改后可直接保存并返回。粘贴或导入标程，按需沿用旧数据、手填正式点或使用生成器。手填答案留空时由标程生成，已有答案会与标程输出核对。
3. 需要时添加输入校验器和对拍程序。点「开始试判」或「生成并试判」。先看结果摘要，再点测试点查看输入、答案、实际输出、用时和内存。长输出只预览开头，出现 WA 时会另列第一处差异。
4. 试判符合预期后可以「下载题包」。点「应用到题目」会分别列出新旧样例数和正式点数，确认后才替换数据。已有提交、已发布、已锁定或绑定积分赛的题目不能在试判页替换数据。程序保留在个人草稿中，比赛仍需单独核对「本场评测机验题」。

## 修改样例与测试数据

- 在线新建题目时，保存题面会同时保存公开样例文件。试判自动带入这些样例。试判中勾选「作为公开样例」的手填输入，会在题包中生成对应的题面样例和文件，确认应用后同步到原题。正式点不会自动公开。
- 在「编辑题面」直接查看和修改旧题的公开样例。保存时同步更新题面中已关联或与公开文件逐组匹配的样例表。只改样例时，原 PDF 和外部嵌入页保持原样。比赛锁定后样例只读。
- 旧版在线题面没有样例文件时，能识别的成对手写样例会在保存时生成文件。内容相同的样例只显示一次，额外说明和未识别的内容保留在「数据范围与提示」。
- 「按当前草稿重建」会重新处理手填和生成的数据，并保留题面已关联的公开样例。若要新增数据，请先核对沿用范围，避免把上次生成的测试点再算一遍。
- 在「测试数据」同时选择同名的 `.in` 和 `.out` 或 `.ans` 文件，可一次选多组。默认追加为正式点，公开示例需选择「公开样例」。点「核对数据」检查数量，确认后追加到末尾。
- 需要替换全部测试数据时，单独选择 ZIP，公开样例放在 `sample` 目录，正式点放在 `secret` 目录。核对后再确认替换。
- 勾选一个或多个测试点，点「删除所选」核对编号。确认后成对移除输入和答案，其余测试点依次编号。替换或删除前都可下载原数据。

每个账号在每道题上有一份私有草稿。修改草稿时，上次试判详情会保留，下载和应用暂时停用。主动保存或发起试判会更新草稿。取消排队或运行时保留草稿。多个标签页同时修改时，旧版本不能覆盖新版本。题面、限制、数据或附件改变后需要重新试判。

## 配题、验题与发布

1. 评委在「比赛 → 新建比赛」填写赛程。可直接新建题目、导入题面和数据，或从题库选题后点「保存并检查」。同一道题关联多场草稿时，替换数据前会列出影响范围。修改期间关联关系变化，请刷新后重新核对。
2. 从题单的「待处理」查看缺项，按行进入题面、试判或测试数据。题库试判包不含程序。交接时作者可从试判页下载自己保存的程序，决定哪些交给管理员验题。题目因本场提交锁定后，个人作者仍可取回自己的程序，比赛期间暂停下载。
3. 管理员须关联验题队伍。从本场题单点「去验题」，核对场次和题名。使用题库试判包时保留原文件名和题名，把获授权的标程和错解分别放在包内的 `submissions/accepted/` 和 `submissions/wrong_answer/`，再导入。整包更新会替换题面与测试数据。验题程序按本场入队，回到原题行后点「刷新检查」查看判定。
4. 已判定的数据或评测设置发生实质变化时，管理员可从「去重判」核对并重判本场本题的过期提交。判定不符合预期时，先检查程序和数据。修复以后再检查题单。
5. 点「检查发布」，核对比赛名、组别、北京时间、题数及验题情况，再点「确认发布」。训练赛如有允许跳过的提醒，需单独勾选确认。积分赛不能跳过。旧页面无法覆盖新赛程或沿用旧确认。

删除比赛草稿会解除配题关系，并删除本场评测机验题记录。题库题目、测试数据和每个人的试判稿都会保留。

## 程序与数据

- 仅支持普通通过制题和默认文本比较器。比较时忽略 ASCII 大小写和空白差异。交互题和自定义比较器仍由评委在原评测环境中验证。
- 支持 C++17、C++23、Python 3。每份源码最多 128 KiB，整个草稿最多 4 MiB。C++ 可以包含 [testlib.h](https://github.com/MikeMirzayanov/testlib)。没有用户可填写的 shell 命令。
- 生成器每行参数生成一个正式点。比如填两行 `1 100` 和 `2 1000`，分别运行两次。每次按空白拆分为命令行参数，原行也写入标准输入。填了生成器但没有参数时运行一次。每次将完整的标准输出作为一组输入。
- 校验器从标准输入读取完整测试点，以退出码 0 表示合法。标程和对拍程序从标准输入读取数据，向标准输出写答案。
- 可以添加最多 5 个对拍程序。正解要求全部通过，错解必须至少在一个正式点得到 WA，慢解必须至少在一个正式点得到 TLE。编译失败、运行错误和输出超限不能代替预期的 WA。
- 样例和正式点合计最多 100 个，至少有一个正式点。输入要求非空，无重复，使用 UTF-8 文本。单文件最多 8 MiB，解压后合计最多 32 MiB，题包最多 8 MiB。题目输出限制小于 8 MiB 时按题目限制执行。
- 下载的是 [DOMjudge 题包](https://www.domjudge.org/docs/manual/9.0/problem-format.html)，含题面、限制、样例、正式数据和原题附件。生成器、校验器、标程及对拍源码只保存在作者私有草稿中。本站只在原账号重新导入当前保存且字节完全相同的试判包时保留原附件和可编辑题面。其他上传包按外部题包处理。
- 后台使用独立隔离进程，Python 使用 CPython。耗时和内存供出题时参考。正式比赛期间暂停执行，赛后重新领取。试判不产生参赛记录，不计入正式榜单，也不替代赛前检查中的原生 Judgehost 判定。

## 校内服务器安装

先按[迁移指南](../MIGRATION.md)验证数据库和 DOMserver 备份。在仓库根目录以 `xmu` 身份操作。使用本站的 MariaDB 本机套接字。执行过迁移指南中的 `scripts/build.sql` 后可以跳过建表步骤。表内含未公开程序、测试数据及题包，按题库备份的权限管理。

```bash
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge < scripts/build.sql
```

编译环境需有 `/usr/bin/g++` 和 `/usr/bin/python3`。安装固定版本的 testlib 头文件和独立的 systemd 单元。套接字只允许试判工作进程的账号访问。每次编译和该程序的多次运行共用独立的动态用户、临时目录和资源限额，无外网。不要在 Web 进程中直接执行作者代码。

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

按迁移指南更新扩展并重载 PHP 后，启用试判服务。更新试判 PHP 代码时，在没有试判运行时单独重启 `xmu-judge-build.service`。这不会重启正式评测机。

```bash
sudo systemctl enable --now xmu-judge-build-run.socket xmu-judge-build.service
systemctl is-active xmu-judge-build-run.socket xmu-judge-build.service
sudo -u xmudb /etc/xmu-judge/cli mariadb --no-defaults --socket=/run/xmu-judge-db/mysql.sock domjudge \
  -e "SELECT IS_USED_LOCK('xmu_build_worker') IS NOT NULL AS worker_ready"
```

工作进程每次只处理一个任务，同一账号最多排队或运行一个任务。单次试判预算 8 分钟，在运行步骤间检查取消与赛程。进程重启会重新领取中断的任务。服务离线时可以保存草稿或取消排队。回退时停用这两个新增单元，恢复上个版本的扩展和编译缓存并重载 PHP。保留 `xmu_problem_build` 表与已应用的数据，避免覆盖后续提交。

## 隔离验证

在独立预览库执行 `scripts/build.sql` 并安装扩展。使用独立的隔离运行套接字，在预览实例的 webapp 目录运行 `XMU_BUILD_SOCKET=/run/xmu-build-preview.sock php bin/console xmu:build:work`。Windows 和 WSL 预览不会自动启用试判服务。

在项目根目录运行 `php tests/problem_trial.php`。准备好 Playwright 和 Chromium 后运行 `python3 -B tests/problem_build.py --isolated-url http://127.0.0.1:54982 --username xmu-solo`，按提示输入测试账号密码。测试会在隔离库新建私有题并校验导入、写入、取消与旧版本拒绝。用相同参数运行 `tests/testdata.py`，验证多组文件追加、样例同步、取消删除和批量删除。不要指向线上。

用隔离站的办赛账号运行 `python3 -B tests/contest_draft.py --isolated-url http://127.0.0.1:54982 --username qa-jury`。测试会创建一场草稿，导入一道合成题并保存私人试判稿，验证旧标签页不能覆盖、发布或删除更新后的草稿。删除本次新建的草稿后，再比对保留下来的测试数据与程序。
