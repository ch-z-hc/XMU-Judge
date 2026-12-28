"""在临时目录检查备份轮转。只替换数据库导出命令，压缩、校验和清理均执行原脚本。"""
import os
from pathlib import Path
import socket
import subprocess
import tempfile


def check():
    script = (Path(__file__).resolve().parents[1] / 'scripts/backup-db.sh').read_text()
    dump = '/etc/xmu-judge/cli mariadb-dump'
    assert script.count(dump) == 1
    script = script.replace(dump, 'dump_fixture')
    fixture = r"""dump_fixture() {
        [[ " $* " == *" --max-allowed-packet=128M "* ]] || return 1
        for table in problem submission user xmu_person; do
            printf 'CREATE TABLE `%s` ();\n' "$table"
        done
        echo '-- Dump completed on test'
    }
    """
    with tempfile.TemporaryDirectory() as tmp, socket.socket(socket.AF_UNIX) as sock:
        root = Path(tmp)
        sock.bind(str(root / 'db.sock'))

        def run(keep, exporter=fixture):
            env = dict(os.environ, XMU_DB_NAME='domjudge', XMU_BACKUP_DIR=tmp + '/',
                       MYSQL_UNIX_PORT=str(root / 'db.sock'), XMU_BACKUP_KEEP=keep)
            return subprocess.run(['bash'], input=exporter + script, text=True, capture_output=True, env=env)

        def archive(name):
            path = root / f'domjudge-{name}.sql.gz'
            checksum = path.with_suffix('.gz.sha256')
            for item in (path, checksum):
                item.write_bytes(b'fixture')
            return path, checksum

        old = archive('20000101-040000')
        recent = archive('20000102-040000')
        manual = archive('manual-20000103-040000')
        unpaired, checksum = archive('20000104-040000')
        checksum.unlink()
        before = set(root.iterdir())
        for value in ('0', '-1', 'abc', '08', '18446744073709551616'):
            result = run(value)
            assert result.returncode and 'XMU_BACKUP_KEEP' in result.stderr, value
            assert set(root.iterdir()) == before
        assert run('1', 'dump_fixture() { return 1; }\n').returncode
        assert set(root.iterdir()) == before
        result = run('2')
        assert result.returncode == 0, result.stderr
        assert not any(path.exists() for path in old)
        assert all(path.read_bytes() == b'fixture' for path in recent + manual)
        assert unpaired.read_bytes() == b'fixture'
        created = set(root.iterdir()) - before
        assert len(created) == 2
        checksum, = [path for path in created if path.suffix == '.sha256']
        subprocess.run(['sha256sum', '--status', '-c', checksum.name], cwd=root, check=True)


if __name__ == '__main__':
    check()
    print('备份保留份数、轮转和校验文件检查通过。')
