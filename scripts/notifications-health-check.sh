#!/usr/bin/env bash
set -uo pipefail

# Host cron health-check & alarm script for Phase 1 Notifications.
# Reads OPS_ALERT_WEBHOOK_URL from an env file OUTSIDE the git repository.
# Example crontab (every 5 minutes):
#   */5 * * * * /path/to/GTD-MOVLOG-WEB/scripts/notifications-health-check.sh >> /var/log/gtd-notif-health.log 2>&1

ALERT_ENV_FILE="${ALERT_ENV_FILE:-/etc/gtd/alerts.env}"
if [[ -f "$ALERT_ENV_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$ALERT_ENV_FILE"
fi

APP_CONTAINER="${APP_CONTAINER:-lms_app}"
WORKER_CONTAINER="${WORKER_CONTAINER:-lms_queue_notifications}"
POSTGRES_CONTAINER="${POSTGRES_CONTAINER:-lms_postgres}"
DB_USER="${DB_USER:-lms_user}"
DB_NAME="${DB_NAME:-lms_db}"
QUEUE_CONNECTION_NAME="${QUEUE_CONNECTION_NAME:-redis_notifications}"
QUEUE_NAME="${QUEUE_NAME:-notifications}"
QUEUE_MAX="${QUEUE_MAX:-100}"
FAILED_WINDOW_MINUTES="${FAILED_WINDOW_MINUTES:-15}"
OPS_ALERT_WEBHOOK_URL="${OPS_ALERT_WEBHOOK_URL:-}"
ALERT_LOG_FILE="${ALERT_LOG_FILE:-}"
ALERT_COOLDOWN_SECONDS="${ALERT_COOLDOWN_SECONDS:-900}"
ALERT_STATE_FILE="${ALERT_STATE_FILE:-/tmp/gtd-notif-alert.last}"

ISSUES=()

# (a) Check queue:monitor status (ALERT if size >= QUEUE_MAX)
MONITOR_JSON="$(docker exec "$APP_CONTAINER" php artisan queue:monitor "${QUEUE_CONNECTION_NAME}:${QUEUE_NAME}" --max="$QUEUE_MAX" --json 2>&1)"
MONITOR_RC=$?
if [[ $MONITOR_RC -ne 0 ]]; then
    ISSUES+=("queue_monitor_failed: ${MONITOR_JSON}")
else
    QUEUE_CHECK="$(printf '%s' "$MONITOR_JSON" | php -r '
        $raw = stream_get_contents(STDIN);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data[0])) {
            echo "PARSE_ERROR";
            exit(0);
        }
        $q = $data[0];
        $status = $q["status"] ?? "UNKNOWN";
        $size = $q["size"] ?? "?";
        $pending = $q["pending"] ?? "?";
        $reserved = $q["reserved"] ?? "?";
        echo $status . "|" . $size . "|" . $pending . "|" . $reserved;
    ')"
    IFS='|' read -r Q_STATUS Q_SIZE Q_PENDING Q_RESERVED <<< "$QUEUE_CHECK"
    if [[ "$Q_STATUS" == "ALERT" ]]; then
        ISSUES+=("queue_alert: ${QUEUE_CONNECTION_NAME}:${QUEUE_NAME} size=${Q_SIZE} (pending=${Q_PENDING}, reserved=${Q_RESERVED}, max=${QUEUE_MAX})")
    elif [[ "$Q_STATUS" != "OK" ]]; then
        ISSUES+=("queue_monitor_unexpected: ${QUEUE_CHECK}")
    fi
fi

# (b) Check failed_jobs in the last FAILED_WINDOW_MINUTES minutes
FAILED_COUNT="$(docker exec "$POSTGRES_CONTAINER" psql -U "$DB_USER" -d "$DB_NAME" -t -A -c \
    "SELECT count(*) FROM failed_jobs WHERE failed_at >= now() - interval '${FAILED_WINDOW_MINUTES} minutes';" 2>&1)"
FAILED_RC=$?
if [[ $FAILED_RC -ne 0 ]]; then
    ISSUES+=("failed_jobs_query_error: ${FAILED_COUNT}")
elif [[ "$FAILED_COUNT" =~ ^[0-9]+$ ]] && (( FAILED_COUNT > 0 )); then
    ISSUES+=("failed_jobs_detected: ${FAILED_COUNT} failed job(s) in last ${FAILED_WINDOW_MINUTES} minutes (db=${DB_NAME})")
fi

# (c) Check worker container running state
WORKER_RUNNING="$(docker inspect -f '{{.State.Running}}' "$WORKER_CONTAINER" 2>/dev/null | tr -d '\r\n')"
WORKER_RUNNING="${WORKER_RUNNING:-missing}"
if [[ "$WORKER_RUNNING" != "true" ]]; then
    ISSUES+=("worker_not_running: container ${WORKER_CONTAINER} state=${WORKER_RUNNING}")
fi

TIMESTAMP="$(date -u +"%Y-%m-%dT%H:%M:%SZ")"
NOW_EPOCH="$(date +%s)"
HOST_NAME="$(hostname)"

if (( ${#ISSUES[@]} == 0 )); then
    rm -f "$ALERT_STATE_FILE"
    echo "[${TIMESTAMP}] OK: queue=${QUEUE_CONNECTION_NAME}:${QUEUE_NAME} (size=${Q_SIZE:-0}, max=${QUEUE_MAX}), failed_${FAILED_WINDOW_MINUTES}m=0, worker=${WORKER_CONTAINER}(running)"
    exit 0
fi

SUMMARY="GTD Notifications Alert (${HOST_NAME} @ ${TIMESTAMP}):"
for issue in "${ISSUES[@]}"; do
    SUMMARY+=$'\n'"- ${issue}"
done

PAYLOAD="$(SUMMARY_TEXT="$SUMMARY" php -r 'echo json_encode(["text" => getenv("SUMMARY_TEXT")], JSON_UNESCAPED_UNICODE);')"

echo "$SUMMARY" >&2

if [[ -f "$ALERT_STATE_FILE" ]] && (( ALERT_COOLDOWN_SECONDS > 0 )); then
    LAST_ALERT_EPOCH="$(cat "$ALERT_STATE_FILE" 2>/dev/null || echo 0)"
    if [[ "$LAST_ALERT_EPOCH" =~ ^[0-9]+$ ]] && (( NOW_EPOCH - LAST_ALERT_EPOCH < ALERT_COOLDOWN_SECONDS )); then
        REMAINING=$(( ALERT_COOLDOWN_SECONDS - (NOW_EPOCH - LAST_ALERT_EPOCH) ))
        echo "[${TIMESTAMP}] Alert suppressed by cooldown (${REMAINING}s remaining; state=${ALERT_STATE_FILE})" >&2
        exit 1
    fi
fi

if [[ -n "$ALERT_LOG_FILE" ]]; then
    echo "$PAYLOAD" >> "$ALERT_LOG_FILE"
    echo "$NOW_EPOCH" > "$ALERT_STATE_FILE"
    echo "[${TIMESTAMP}] Alert written to log target: ${ALERT_LOG_FILE}" >&2
elif [[ -n "$OPS_ALERT_WEBHOOK_URL" ]]; then
    if curl -fsS -m 10 -X POST -H "Content-Type: application/json" -d "$PAYLOAD" "$OPS_ALERT_WEBHOOK_URL" >/dev/null; then
        echo "$NOW_EPOCH" > "$ALERT_STATE_FILE"
    else
        echo "[${TIMESTAMP}] ERROR: Failed to deliver alert to OPS_ALERT_WEBHOOK_URL" >&2
    fi
else
    echo "[${TIMESTAMP}] WARNING: OPS_ALERT_WEBHOOK_URL not set (checked ${ALERT_ENV_FILE})" >&2
fi

exit 1
