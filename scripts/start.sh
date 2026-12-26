#!/usr/bin/env bash
source "$(dirname "$0")/env.sh"
launch_lock
if ! managed web; then
  /usr/bin/python3 - "$PORT" <<'PY'
import socket, sys
with socket.socket() as sock:
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    try:
        sock.bind(("127.0.0.1", int(sys.argv[1])))
    except OSError:
        sys.exit(f"端口 {sys.argv[1]} 已被占用，未启动其他服务。")
PY
fi

bash "$PROJECT/scripts/install.sh" --locked
if ! managed web; then
  echo "启动 DOMserver…"
  nohup setsid bash "$PROJECT/scripts/web.sh" </dev/null >>"$BASE/web.log" 2>&1 9>&- &
fi
ready=0
for _ in {1..24}; do
  if [[ $(curl --noproxy '*' -s --max-time 5 "$DJ_URL/" -o /dev/null -w '%{http_code}') == 200 ]]; then
    ready=1
    break
  fi
  sleep 0.25
done
if [[ $ready == 0 ]] || ! managed web; then
  echo "首页未能就绪。请查看 $BASE/web.log 和 $SERVER/webapp/var/log/prod.log" >&2
  exit 1
fi

echo "XMU Judge 本机预览已启动  $DJ_URL/contests"
echo "本机未连接评测机，新提交会一直排队。运行 Accounts.cmd 查看账号和初始密码。"
