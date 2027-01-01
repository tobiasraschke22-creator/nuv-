#!/bin/sh
# Ringtagebuch – Hintergrund-Aufgabe (läuft als Paket-Dienst, wie bei NununuMe).
# Ruft alle 5 Minuten push.php?cron=… auf; die App verschickt dann fällige Erinnerungen.
APP="/var/services/web_packages/ringtagebuch"
CONFIG="${APP}/data/config.php"
LOG_FILE="/var/packages/ringtagebuch/var/hintergrund.log"
WAIT_PID=""
trap '[ -n "${WAIT_PID}" ] && kill "${WAIT_PID}" 2>/dev/null; echo "$(date "+%Y-%m-%d %H:%M:%S") Hintergrund-Aufgabe beendet"; exit 0' TERM INT
pause() { sleep "$1" & WAIT_PID=$!; wait "${WAIT_PID}"; WAIT_PID=""; }
log() { echo "$(date '+%Y-%m-%d %H:%M:%S') $*"; }
trim_log() {
    [ -f "${LOG_FILE}" ] || return 0
    if [ "$(wc -c < "${LOG_FILE}" 2>/dev/null || echo 0)" -gt 262144 ]; then
        tail -n 500 "${LOG_FILE}" > "${LOG_FILE}.tmp" && cat "${LOG_FILE}.tmp" > "${LOG_FILE}"
        rm -f "${LOG_FILE}.tmp"
    fi
}
log "Hintergrund-Aufgabe gestartet"
pause 20
# Beim ersten Mal die Schlüssel anlegen lassen (push.php legt config.php an)
[ -f "${CONFIG}" ] || curl -s -m 30 -o /dev/null "http://127.0.0.1/ringtagebuch/push.php?info"
while true; do
    TOKEN=""
    [ -f "${CONFIG}" ] && TOKEN=$(tail -n +2 "${CONFIG}" | grep -o '"cron_token":"[A-Za-z0-9_-]*"' | head -n 1 | cut -d'"' -f4)
    if [ -n "${TOKEN}" ]; then
        OUT=$(curl -s -m 100 "http://127.0.0.1/ringtagebuch/push.php?cron=${TOKEN}" 2>/dev/null | head -n 1)
        case "${OUT}" in
            OK\ 0) : ;;
            OK*) log "Erinnerungen gesendet: ${OUT#OK }" ;;
            *) log "Aufruf fehlgeschlagen: ${OUT:-keine Antwort}" ;;
        esac
        trim_log
        pause 300
    else
        curl -s -m 30 -o /dev/null "http://127.0.0.1/ringtagebuch/push.php?info"
        pause 60
    fi
done
