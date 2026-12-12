#!/usr/bin/env bash
set -euo pipefail
cd /workspace
find VUS_LandingPage_BanGiao/04_MaNguon_WordPress -name '*.php' -print0 | xargs -0 -n1 php -l
for script in scripts/*.sh tests/*.sh; do bash -n "$script"; done
php tests/php-delivery.php
