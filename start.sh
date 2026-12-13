#!/bin/sh
command -v php >/dev/null 2>&1 || { echo "No se encontró PHP en PATH." >&2; exit 1; }
exec php "$(dirname "$0")/scripts/server.php" start
