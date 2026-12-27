# 题库试判

## 出一道题

1. 从「题库 → 添加题目 → 新建题目」填写题面，点「创建并试判」。已有的私有题直接点「试判」。要调整时间或内存限制，点右上角的设置图标。题面有规范问题时，展开「题面检查」即可查看详情。
2. 粘贴或导入标程。可以沿用已有数据、添加手填输入、填写生成器，也可以混用。手填输入默认是正式点，勾选「作为公开样例」后才会作为样例。答案留空由标程生成，已有答案则与标程输出核对。
3. 需要时添加输入校验器和对拍程序。点「生成并试判」，等待每个测试点的判定。点击测试点可展开输入、答案、错解输出以及各程序用时和内存。长内容只预览开头。
4. 试判符合预期后可「下载题包」，也可以点「应用到题目」核对点数并确认。只有确认后才会写入测试数据。已有提交、已发布、已锁定或绑定积分赛的题目不能在这里替换数据。

每个账号在每道题上有一份私有草稿。主动保存或发起试判会替换该草稿和上一次结果。取消排队或运行时保留草稿。多个标签页同时修改时，旧版本不能覆盖新版本。题面、限制、数据或附件改变后需要重新试判。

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

在项目根目录运行 `php tests/problem_trial.php`。准备好 Playwright 和 Chromium 后运行 `python3 -B tests/problem_build.py --isolated-url http://127.0.0.1:54982 --username xmu-solo`，按提示输入测试账号密码。测试会在隔离库新建私有题并校验导入、写入、取消与旧版本拒绝。不要指向线上。
