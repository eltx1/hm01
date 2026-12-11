#!/usr/bin/env bash
set -euo pipefail

# GitHub runner images can use either legacy lists or Deb822 source files.
# Replace Ubuntu's Azure mirror and the official runner mirror indirection;
# retain suites, components and trust keys. The runner's apt-mirrors.txt gives
# the Azure mirror first priority even when sources contain no Azure URL.
apt_sources_root="${1:-/etc/apt}"
shopt -s nullglob
for source_file in "$apt_sources_root/sources.list" \
    "$apt_sources_root/sources.list.d/"*.list \
    "$apt_sources_root/sources.list.d/"*.sources; do
    [[ -f "$source_file" ]] || continue
    if grep -Eq '(https?://azure\.archive\.ubuntu\.com/ubuntu|mirror\+file:/etc/apt/apt-mirrors\.txt)([/[:space:]]|$)' "$source_file"; then
        sed -i -E 's#(https?://azure\.archive\.ubuntu\.com/ubuntu|mirror\+file:/etc/apt/apt-mirrors\.txt)([/[:space:]]|$)#https://archive.ubuntu.com/ubuntu\2#g' "$source_file"
    fi
done

# Some hosted Ubuntu 26.04 runners (image 20261207) boot with an empty
# ubuntu.sources, so apt sees only third-party repositories and every Ubuntu
# package is missing (actions/runner-images#15501). Restore the standard
# signed Deb822 source for the running release; non-empty files are untouched.
ubuntu_sources="$apt_sources_root/sources.list.d/ubuntu.sources"
os_release="${2:-/etc/os-release}"
if [[ -f "$ubuntu_sources" ]] && ! grep -q '[^[:space:]]' "$ubuntu_sources" && [[ -r "$os_release" ]]; then
    codename="$(. "$os_release" && printf '%s' "${VERSION_CODENAME:-${UBUNTU_CODENAME:-}}")"
    if [[ "$codename" =~ ^[a-z]+$ ]]; then
        cat > "$ubuntu_sources" <<SOURCES
Types: deb
URIs: https://archive.ubuntu.com/ubuntu
Suites: $codename $codename-updates $codename-backports
Components: main restricted universe multiverse
Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg

Types: deb
URIs: https://security.ubuntu.com/ubuntu
Suites: $codename-security
Components: main restricted universe multiverse
Signed-By: /usr/share/keyrings/ubuntu-archive-keyring.gpg
SOURCES
        echo "Restored empty $ubuntu_sources for $codename"
    fi
fi
