#!/usr/bin/env bash
# 校内 Ubuntu 24.04 x86_64。依赖只解包到专用目录，不替换系统组件。
set -euo pipefail
umask 077
cd "$(dirname "$0")/../.."
root=/usr/local/lib/xmu-judge-qoj-desktop
mod=scripts/qoj
con=extension/resources/qoj/connector
[[ $EUID != 0 && $(uname -m) == x86_64 && ! -e "$root" ]]
work=$(mktemp -d)
trap 'rm -r -- "$work"' EXIT
python3 -IB "$mod/install-browser.py" "$work/tool"
driver="$work/tool/playwright/driver"
export PLAYWRIGHT_BROWSERS_PATH="$work/pw"
"$driver/node" "$driver/package/cli.js" install chromium --no-shell
chrome=("$work"/pw/chromium-*/chrome-linux64)
[[ ${#chrome[@]} == 1 && -x "${chrome[0]}/chrome" ]]
pkgs=(tigervnc-standalone-server tigervnc-common x11-xkb-utils libxfont2 libfontenc1 libxkbfile1 libunwind8 libpixman-1-0 libxcursor1 libxtst6 libgnutls30t64 libgcrypt20
      libtasn1-6 libgmp10 libxi6 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libasound2t64 libgbm1
      libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libatspi2.0-0t64
      libwayland-server0 libdrm2 libxshmfence1 libavahi-common3 libavahi-client3 libwayland-client0 fonts-wqy-microhei libgl1 libglx0 libglvnd0
      novnc python3-websockets)
(
    cd "$work"
    for package in "${pkgs[@]}"; do
        if [[ $package == novnc || $package == python3-websockets || $package == tigervnc-* || $package == x11-xkb-utils ||
            $(dpkg-query -W '-f=${db:Status-Status}' "$package" 2>/dev/null || true) != installed ]]; then
            apt-get download "$package"
        fi
    done
    for file in *.deb; do dpkg-deb -x "$file" dist; done
)
test -z "$(find "$work/dist" "${chrome[0]}" -perm /6000)"
sudo install -d -m755 "$root" "$root/client"
sudo cp -a --no-preserve=ownership "$work/dist" "$root/dist"
sudo cp -a --no-preserve=ownership "${chrome[0]}" "$root/chrome"
sudo cp -a --no-preserve=ownership "$work/dist/usr/share/novnc/"{core,vendor} "$root/client/"
sudo cp --no-preserve=ownership "$work/dist/usr/share/doc/novnc/copyright" "$root/client/LICENSE"
sudo chmod -R a+rX,go-w "$root"
sudo install -m644 "$mod/desktop.py" "$mod/seat.py" "$mod/fonts.conf" "$root/"
sudo install -Dm644 "$con/manifest.json" "$root/connector/manifest.json"
sudo install -m644 "$con/reader.js" "$con/bridge.js" "$root/connector/"
sudo install -m644 "$mod/xmu-judge-qoj-chrome" /etc/apparmor.d/
sudo apparmor_parser -r /etc/apparmor.d/xmu-judge-qoj-chrome
sudo install -m644 "$mod/xmu-judge-qoj-seat.socket" "$mod/xmu-judge-qoj-seat@.service" \
    "$mod/xmu-judge-qoj-desktop.service" /etc/systemd/system/
sudo install -m644 "$mod/desktop-nginx.conf" /etc/xmu-judge/qoj-desktop.conf
sudo systemctl daemon-reload
sudo systemctl enable --now xmu-judge-qoj-desktop.service
systemctl is-active xmu-judge-qoj-desktop.service xmu-judge-qoj-seat.socket
