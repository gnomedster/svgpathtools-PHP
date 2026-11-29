#!/usr/bin/env bash
cd "$(dirname "$0")/.." || exit 1
status=0
while IFS= read -r file; do
  if ! php -l "$file" >/dev/null 2>&1; then
    php -l "$file"
    status=1
  fi
done < <(find src tools -name '*.php' -type f | sort)
if [ "$status" -eq 0 ]; then echo "All PHP files have valid syntax."; fi
exit "$status"
