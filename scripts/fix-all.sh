#!/bin/bash
set -e
echo "RTX SMS: legacy fix script retired. All known source fixes are integrated in this package."
echo "For an existing database, run:"
echo "  mariadb -u root mbc_sms < database/migrations/rtx_fixed_upgrade.sql"
echo "Default Manager login remains: MBCSMS / MBCSMS"
