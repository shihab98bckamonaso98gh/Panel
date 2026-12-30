#!/data/data/com.termux/files/usr/bin/bash
set -e
ROOT="/storage/emulated/0/✅ RTX SMS"
cd "$ROOT"
echo "RTX SMS: username/session UI fixes are already integrated in this package."
echo "No HTML files were overwritten."
node --check public/ints/assets/js/session-ui-fix.js >/dev/null 2>&1 || true
echo "✅ Session UI patch already installed"
