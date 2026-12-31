#!/bin/sh
# 사이트, 백업, 디스크를 확인하고 문제가 생기거나 풀리면 한 번씩 알립니다. compose.prod.yaml의 monitor 서비스가 실행합니다.
# 이 서버 자체가 멈추면 알릴 수 없으므로, 외부의 접속 감시 서비스도 함께 쓰세요.
set -u
mkdir -p /tmp/monitor

notify() {
    echo "$1"
    [ -n "${ALERT_WEBHOOK_URL:-}" ] || return 0
    # Slack의 Incoming Webhook 형식입니다. Discord는 웹훅 주소 끝에 /slack을 붙이면 같은 형식을 받습니다.
    php -r 'echo json_encode(["text" => $argv[1]], JSON_UNESCAPED_UNICODE);' "[$SITE_DOMAIN] $1" \
        | curl -fsS -m 10 -o /dev/null -H 'Content-Type: application/json' --data-binary @- "$ALERT_WEBHOOK_URL"
}

# report <이름> <설명> <확인 결과: 0이면 정상>
# 상태는 "이어서 실패한 횟수, 알린 상태(ok 또는 down)"로 기록합니다.
# 세 번 이어서 실패해야 알리므로 재시작 중에는 울리지 않습니다.
report() {
    count=0
    known=ok
    if [ -f "/tmp/monitor/$1" ]; then
        read -r count known < "/tmp/monitor/$1"
    fi
    # 알림을 보내지 못하면 알린 상태를 바꾸지 않고 다음에 다시 보냅니다.
    if [ "$3" -eq 0 ]; then
        count=0
        if [ "$known" = down ] && notify "복구: $2"; then known=ok; fi
    else
        count=$((count + 1))
        if [ "$count" -ge 3 ] && [ "$known" = ok ] && notify "문제: $2"; then known=down; fi
    fi
    echo "$count $known" > "/tmp/monitor/$1"
}

recent() { find /backups -maxdepth 1 -name "$1" -mmin -1560 | grep -q .; }

while true; do
    # Caddy에 바로 연결해 인증서, 앱, DB를 한 번에 확인합니다.
    curl -fsS -m 15 -o /dev/null --connect-to "::caddy:443" "https://$SITE_DOMAIN/"
    report site "사이트 접속" $?

    recent 'board-*.tar.gz'
    report backup "26시간 안의 백업" $?

    if [ -n "${BACKUP_S3_BUCKET:-}" ]; then
        recent '.offsite-ok'
        report offsite "26시간 안의 외부 백업" $?
    fi

    [ "$(df -P /backups | awk 'NR == 2 { print $5 + 0 }')" -lt 90 ]
    report disk "디스크 사용량 90% 미만" $?

    sleep "${MONITOR_INTERVAL:-60}"
done
