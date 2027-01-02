"""从当前工作区打包独立 DOMserver 所需的扩展和示例题库。"""
import argparse
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

ROOT = Path(__file__).resolve().parents[1]
FILES = (
    'MIGRATION.md', 'fixtures/seed.php', 'fixtures/problems.json',
    'docs/qoj.md', 'scripts/qoj.sql', 'tests/qoj.py', 'tests/qoj_access.php', 'scripts/qoj/sandbox.py',
    'scripts/qoj/xmu-judge-qoj.service', 'scripts/qoj/xmu-judge-qoj-run.socket',
    'scripts/qoj/xmu-judge-qoj-run@.service', 'extension/resources/qoj/AGENTS.md', 'extension/resources/qoj/example.json',
    'extension/resources/qoj/worker.py', 'extension/resources/qoj/sources.py',
    'extension/resources/qoj/generator.py', 'extension/resources/qoj/verify.py',
    'scripts/qoj/install-browser.py',
    'extension/resources/qoj/qoj_document.py', 'scripts/qoj/xmu-judge-qoj-pdf.socket',
    'scripts/qoj/xmu-judge-qoj-pdf@.service', 'scripts/qoj/render.py',
    'extension/resources/qoj/connector/manifest.json', 'extension/resources/qoj/connector/bridge.js',
    'extension/resources/qoj/connector/reader.js', 'scripts/qoj/seat.py', 'scripts/qoj/desktop.py',
    'scripts/qoj/desktop-nginx.conf', 'scripts/qoj/fonts.conf', 'scripts/qoj/xmu-judge-qoj-chrome',
    'scripts/qoj/xmu-judge-qoj-desktop.service', 'scripts/qoj/xmu-judge-qoj-seat.socket',
    'scripts/qoj/xmu-judge-qoj-seat@.service', 'scripts/qoj/install-desktop.sh',
    'scripts/extension.sh', 'scripts/submission-files.php', 'scripts/lan-nginx.conf',
    'scripts/branding.php', 'scripts/jury.php', 'scripts/jury_views.php', 'scripts/render-rating.cjs',
    'scripts/https/tls.conf', 'scripts/https/redirect.conf', 'scripts/https/credentials.conf', 'scripts/https/deploy-certificate.sh',
    'scripts/judgehost-9.0.2.patch', 'scripts/judge-languages.php', 'scripts/judge-cpp23.php',
    'scripts/sessions.sql', 'tests/login_session.py',
    'scripts/email.sql', 'scripts/configure-mail.py', 'tests/email_accounts.py',
    'scripts/rating.sql', 'scripts/flags.sql', 'scripts/display.sql',
    'scripts/feedback.sql', 'tests/feedback.py',
    'scripts/contest_registration.sql', 'tests/contest_registration.php', 'tests/schedule_concurrency.php',
    'tests/contest_access_guards.php', 'tests/contest_draft.py', 'tests/contest_problem_lock.py',
    'tests/problem_preservation.php', 'tests/testdata.py', 'tests/submission_access.php', 'tests/virtual_ui.py',
    'scripts/members.sql', 'scripts/awards.sql', 'scripts/practice.sql', 'scripts/virtual_participation.sql', 'scripts/srk_vp.sql', 'tests/virtual_participation.php',
    'scripts/authors.sql', 'scripts/problem_deleted.sql', 'scripts/divisions.sql',
    'tests/rating.php', 'tests/awards.php', 'tests/images.php', 'tests/preview.py', 'tests/preflight.php', 'tests/problems.py', 'tests/jury.py',
    'tests/registration.py', 'tests/author.py', 'tests/archived_clarification.py',
    'docs/problem-building.md', 'scripts/build.sql', 'scripts/private_submission.sql', 'scripts/backup-db.sh', 'scripts/build/sandbox.py',
    'scripts/build/xmu-judge-build.service', 'scripts/build/xmu-judge-build-run.socket',
    'scripts/build/xmu-judge-build-run@.service', 'tests/problem_trial.php', 'tests/problem_build.py', 'tests/statement_lint.php',
    'scripts/assist.sql', 'scripts/build/assist.py', 'scripts/build/xmu-judge-assist.service',
    'scripts/build/xmu-judge-assist-model.socket', 'scripts/build/xmu-judge-assist-model@.service',
    'scripts/env.sh', 'tests/trial_diagnostics.py', 'tests/statement_isolation.php', 'tests/problem_download.php',
    'tests/trial_fixture.py', 'tests/trial_comparators.py', 'tests/trial_assist.py', 'tests/problem_review.php',
    'tests/review_counterexample.php', 'tests/review_repair.php', 'tests/review_privacy.php',
    'tests/review_statement.php', 'tests/assist_approval.php',
    'extension/src/Controller/XmuProblemsetController.php',
    'extension/templates/xmu/problemset/show.html.twig',
    'extension/config/packages/xmu_navigation.yaml',
    'extension/public/js/xmu-problem-submit.js',
    'extension/resources/xmu-example.zip', 'extension/resources/seasons.json',
)
ASSETS = {'.css', '.ico', '.jpg', '.js', '.png', '.svg', '.ttf', '.woff', '.woff2'}


def package_files():
    files = {ROOT / name for name in FILES}
    files.update(ROOT / f'problem-packages/xmu-{letter}.zip' for letter in 'ABCDEFGHIJ')
    for folder, types in [('public', ASSETS), ('src', {'.php'}), ('templates', {'.twig'}), ('config', {'.yaml'})]:
        for path in (ROOT / 'extension' / folder).rglob('*'):
            if path.suffix.lower() in types and not path.is_dir():
                files.add(path)
    for path in sorted(files):
        rel = path.relative_to(ROOT)
        if not path.is_file() or path.resolve() != path or any(part.startswith('.') for part in rel.parts):
            raise SystemExit(f'请检查缺失或异常的迁移文件 {rel}')
    return sorted(files)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', nargs='?', type=Path, default=ROOT / 'XMU-Judge-transfer.zip')
    output = parser.parse_args().output
    files = package_files()
    try:
        with ZipFile(output, 'x', compression=ZIP_DEFLATED, compresslevel=6) as archive:
            for path in files:
                archive.write(path, 'XMU-Judge/' + path.relative_to(ROOT).as_posix())
    except FileExistsError:
        raise SystemExit(f'{output} 已存在，请指定新的输出文件名。') from None
    with ZipFile(output) as archive:
        failed = archive.testzip()
        if failed or len(archive.namelist()) != len(files):
            raise SystemExit(f'迁移包校验失败，请检查 {failed or output}')
    print(f'{output} 包含 {len(files)} 个文件。含示例题的全部测试数据和答案。')


if __name__ == '__main__':
    main()
