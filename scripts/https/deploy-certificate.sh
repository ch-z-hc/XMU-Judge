#!/bin/bash
# Certbot 完成签发后调用。仅 Nginx 服务获得证书读取组。
set -euo pipefail
umask 077
lineage=/etc/letsencrypt/live/xmuxcpc.cn
[[ ${RENEWED_LINEAGE:-} == "$lineage" ]] || exit 0

cd "$lineage"
openssl verify -verify_hostname xmuxcpc.cn -purpose sslserver -untrusted chain.pem cert.pem
openssl x509 -in fullchain.pem -checkend 0 -noout
cmp <(openssl x509 -in fullchain.pem -noout -pubkey) <(openssl pkey -in privkey.pem -pubout)

# 将证书链和私钥一起替换，避免重载时读到不匹配的文件。
dir=/etc/xmu-judge/tls
install -d -o root -g xmu-judge-tls -m 0750 "$dir"
tmp=$(mktemp "$dir/.site.XXXXXXXX")
trap 'rm -f "$tmp"' EXIT
cat fullchain.pem privkey.pem > "$tmp"
chgrp xmu-judge-tls "$tmp"
chmod 0640 "$tmp"
mv -fT "$tmp" "$dir/site.pem"
systemctl reload xmu-judge-nginx.service
