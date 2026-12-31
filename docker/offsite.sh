#!/bin/sh
# 새 백업을 S3 호환 저장소로 복사합니다. COMPOSE_PROFILES=offsite일 때 compose.prod.yaml의 offsite 서비스가 실행합니다.
# 저장소의 파일은 지우지 않습니다. 오래된 백업은 저장소의 수명 주기 규칙으로 지우세요.
set -u
: "${BACKUP_S3_BUCKET:?.env에 BACKUP_S3_BUCKET을 넣으세요}"

while true; do
    # 복사할 것이 없는데 성공으로 표시하지 않도록 첫 백업을 기다립니다.
    if ! find /backups -maxdepth 1 -name 'board-*.tar.gz' | grep -q .; then
        sleep 10
        continue
    fi
    # --immutable: 이미 올린 백업은 덮어쓰지 않습니다.
    if rclone copy /backups "offsite:$BACKUP_S3_BUCKET" --include '/board-*.tar.gz' --immutable --s3-no-check-bucket; then
        touch /backups/.offsite-ok
        echo "외부 백업 확인: $(date)"
    else
        echo "외부 백업 실패" >&2
    fi
    sleep "${OFFSITE_INTERVAL:-3600}"
done
