"""核对迁移包的运行资源和随包文档中的验证命令，不生成含答案的压缩包。"""
from pathlib import Path
import re
import runpy


def check():
    root = Path(__file__).resolve().parents[1]
    package = runpy.run_path(str(root / 'scripts/package.py'))
    files = {path.relative_to(root).as_posix() for path in package['package_files']()}
    required = {'extension/resources/qoj/AGENTS.md'}
    for doc in ('docs/problem-building.md', 'docs/qoj.md'):
        required.add(doc)
        required.update(re.findall(r'(?:tests|scripts)/[\w./-]+\.(?:php|py|sh|sql)\b',
                                   (root / doc).read_text(encoding='utf-8')))
    missing = required - files
    assert not missing, '迁移包缺少文件 ' + '、'.join(sorted(missing))


if __name__ == '__main__':
    check()
    print('迁移包造题规范和验证脚本清单检查通过。')
