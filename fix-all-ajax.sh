#!/data/data/com.termux/files/usr/bin/bash
set -e
ROOT="/storage/emulated/0/✅ RTX SMS"
cd "$ROOT"
echo "RTX SMS: AJAX/DataTables fixes are already integrated in this package."
echo "No files were overwritten."
php -l public/ints/res_legacy.php >/dev/null && echo "✅ AJAX backend syntax OK"
