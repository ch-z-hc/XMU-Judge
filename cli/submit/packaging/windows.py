"""Windows archive entry point. Regular invocations use the same submit core."""

import sys

import install
import submit


if __name__ == '__main__':
    if sys.argv[1:] in (['--install-user'], ['--uninstall-user']):
        sys.exit(install.main(sys.argv[1] == '--uninstall-user'))
    sys.exit(submit.main())
