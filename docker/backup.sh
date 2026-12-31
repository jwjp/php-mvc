#!/bin/sh
# DB와 첨부 파일을 한 파일로 묶습니다. compose.prod.yaml의 backup 서비스가 하루에 한 번 실행합니다.
# 바로 백업: docker compose -f compose.prod.yaml exec backup sh /backup.sh
set -eu
umask 077
export MYSQL_PWD="$DB_PASSWORD"

name="board-$(date +%Y%m%d-%H%M%S)"
work="/backups/.$name"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work"

# DB를 먼저 받습니다. 그 뒤에 올라온 파일이 더 들어갈 수는 있어도, DB에 있는 파일이 빠지지 않습니다.
mysqldump -hdb -uboard --single-transaction --no-tablespaces --result-file="$work/database.sql" board
# --result-file을 쓰면 중간에 실패해도 파일이 남으므로 마지막 줄까지 확인합니다.
tail -n 1 "$work/database.sql" | grep -q 'Dump completed'

code=0
tar -czf "$work/backup.tar.gz" -C "$work" database.sql -C /app/storage uploads || code=$?
# 1은 읽는 동안 폴더가 바뀌었다는 뜻입니다(그사이 파일이 올라온 경우). 그 밖의 오류만 실패로 봅니다.
[ "$code" -le 1 ]
gzip -t "$work/backup.tar.gz"
mv "$work/backup.tar.gz" "/backups/$name.tar.gz"
echo "백업 완료: $name.tar.gz"

# 새 백업이 성공했을 때만 오래된 백업을 지웁니다.
find /backups -maxdepth 1 -name 'board-*.tar.gz' -mtime "+$BACKUP_KEEP_DAYS" -delete
