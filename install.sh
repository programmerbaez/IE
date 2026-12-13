#!/bin/sh
command -v php >/dev/null 2>&1 || { echo "Instala PHP 8.3 CLI y añádelo a PATH." >&2; exit 1; }
exec php "$(dirname "$0")/scripts/setup.php" install "$@"
