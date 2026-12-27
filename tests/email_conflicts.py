"""用区分大小写的内存表验证注册和换绑共用的判重查询。"""
from pathlib import Path
import re
import sqlite3

SRC = Path(__file__).resolve().parents[1] / 'extension' / 'src'


def check():
    accounts = (SRC / 'Service/XmuEmailAccounts.php').read_text(encoding='utf-8')
    query, = re.findall(r"'(SELECT 1 FROM `user` WHERE [^']+ LIMIT 1)'", accounts)
    db = sqlite3.connect(':memory:')
    db.execute('CREATE TABLE user (username TEXT, email TEXT)')
    db.executemany('INSERT INTO user VALUES (?, ?)', [
        ('first', 'Mixed@Example.org'),
        ('second', '  padded@example.org  '),
        ('Legacy@Example.org', None),
    ])
    for address in ('mixed@example.org', 'padded@example.org', 'legacy@example.org', 'Legacy@Example.org'):
        assert db.execute(query, (address, address)).fetchone(), address
    assert not db.execute(query, ('free@example.org',) * 2).fetchone()
    db.close()

    for path in ('Controller/XmuEmailController.php', 'Controller/XmuRegistrationController.php', 'Service/XmuEmailCodes.php'):
        assert 'XmuEmailAccounts::inUse(' in (SRC / path).read_text(encoding='utf-8'), path


if __name__ == '__main__':
    check()
    print('注册和换绑邮箱判重测试通过。')
