#!/bin/sh
# 백업으로 되돌립니다. 지금 있는 DB의 표를 덮어쓰므로 app과 scheduler를 먼저 멈추세요.
# 사용법: docker compose -f compose.prod.yaml exec backup sh /restore.sh board-20270101-030000.tar.gz
set -eu
umask 077
export MYSQL_PWD="$DB_PASSWORD"

file="/backups/$(basename "${1:?백업 파일 이름을 입력하세요}")"
work="/backups/.restore-$$"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work"
tar -xzf "$file" -C "$work"
test -s "$work/database.sql"

mysql -hdb -uboard board < "$work/database.sql"
# 파일 이름은 무작위라 겹치지 않습니다. 백업 뒤에 올라온 파일은 그대로 둡니다.
cp -a "$work/uploads/." /app/storage/uploads/
echo "복원 완료: $(basename "$file")"
