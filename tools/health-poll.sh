#!/usr/bin/env bash
# tools/health-poll.sh — R2 部署观察期 · 本地周期采样脚本
#
# 用法：
#   bash tools/health-poll.sh                   # 默认 15min 周期采样
#   bash tools/health-poll.sh 300               # 自定义 5min 周期
#   bash tools/health-poll.sh --once            # 单次采样后退出（ad-hoc / cron）
#   bash tools/health-poll.sh --check-heartbeat # 心跳陈旧度检查（外部监督者用）
#   BASE=https://staging.example.com bash ...   # 自定义 base URL
#   HEALTH_TOKEN=... bash ...                    # 通过请求头读取 detailed health
#
# 输出：
#   - stdout：每次采样人类可读 + 异常红字告警
#   - tmp/r2-watch-YYYYMMDD.log：CSV 追加（time,url,http_code,latency_ms），
#     新建时 header 下带 `# base=<BASE>` 溯源行；同日文件已存在但 BASE 变更时
#     再追加一条 `# base=` 行标记切换点（漂移可直接归因采样对象）
#   - tmp/health-heartbeat.log：每次运行（含失败退出）留一行
#     `<ISO时间> exit=<code> base=<BASE>` 心跳；外部监督者用 --check-heartbeat
#     读该文件判采样器死活（默认阈值 1800s，HEARTBEAT_MAX_AGE_S 可覆盖）——
#     要求末行 exit=0 且未超阈值才算健康：守卫拒退等非零退出也写心跳，
#     只看时间戳会把「最近一次运行被拒」误报为采样正常
#
# 退出方式：Ctrl-C
#
# STOP 阈值（与 AGENTS.md §Deployment Discipline 对齐）：
#   - 关键 URL HTTP 偏离 200/302/404
#   - dashboard status ≠ ok
#   - admin/health.php status != ok（公开响应只暴露 coarse ok/degraded）
#   - detailed health 响应可选暴露 pending_queue > 50 / disk_free_mb < 500
#   - URL latency > 1000ms（5× baseline）

set -u

BASE="${BASE:-http://127.0.0.1:8765}"
HEARTBEAT_LOG="tmp/health-heartbeat.log"
HEARTBEAT_MAX_AGE_S="${HEARTBEAT_MAX_AGE_S:-1800}"  # 默认 2×15min cron 周期
# env 数字校验：非数字回落默认——否则下方 `-gt` 整数比较解析失败，会把陈旧心跳误判为新鲜。
if ! [[ "$HEARTBEAT_MAX_AGE_S" =~ ^[0-9]+$ ]]; then
    echo "[health-poll] WARN HEARTBEAT_MAX_AGE_S='${HEARTBEAT_MAX_AGE_S}' 非数字，回落默认 1800s"
    HEARTBEAT_MAX_AGE_S=1800
fi

# --check-heartbeat：外部监督者入口——只读心跳文件报告陈旧度，自身不采样、
# 刻意不写心跳（监督者顺手留痕会把「采样器死亡」刷成「刚心跳过」，掩盖失效）。
if [ "${1:-}" = "--check-heartbeat" ]; then
    if [ ! -f "$HEARTBEAT_LOG" ]; then
        echo "[health-poll] FAIL 心跳文件 $HEARTBEAT_LOG 不存在——采样器从未运行或工作目录不可写"
        exit 3
    fi
    last_line=$(tail -n 1 "$HEARTBEAT_LOG" 2>/dev/null)
    # 末行必须是 exit=0 的成功收尾：守卫拒退（exit=2）等失败路径同样写心跳，
    # 只看时间戳新鲜度会把「最近一次运行被拒」误报为采样正常。
    case "$last_line" in
        *" exit=0 "*) ;;
        *)
            echo "[health-poll] FAIL 末行心跳非成功退出（需 exit=0）：${last_line:-<空>}"
            exit 1
            ;;
    esac
    last_ts=$(printf '%s' "$last_line" | awk '{print $1}')
    # ISO→epoch 跨平台：macOS/BSD 用 -j -f，GNU 用 -d；都失败则视为心跳损坏。
    last_epoch=$(date -u -j -f "%Y-%m-%dT%H:%M:%SZ" "$last_ts" +%s 2>/dev/null \
        || date -u -d "$last_ts" +%s 2>/dev/null || printf '')
    if [ -z "$last_epoch" ]; then
        echo "[health-poll] FAIL 心跳文件末行无法解析时间戳：${last_line:-<空>}"
        exit 3
    fi
    age=$(( $(date -u +%s) - last_epoch ))
    if [ "$age" -gt "$HEARTBEAT_MAX_AGE_S" ]; then
        echo "[health-poll] FAIL 心跳陈旧：最后心跳 ${last_ts}（${age}s 前，阈值 ${HEARTBEAT_MAX_AGE_S}s）——采样器疑似失效，检查 cron 授权与 crontab 条目"
        exit 1
    fi
    echo "[health-poll] OK 心跳新鲜：最后心跳 ${last_ts}（${age}s 前，阈值 ${HEARTBEAT_MAX_AGE_S}s）"
    exit 0
fi

# 心跳：挂在 EXIT trap 上，任何退出路径（含守卫拒退、Ctrl-C、cron 下正常跑完）
# 都留一行 `<ISO时间> exit=<code> base=<BASE>`；cron 沙箱下写文件本身可能被拒
# （Operation not permitted）——|| true 兜底，心跳是尽力而为的留痕，不阻断脚本。
# tmp/ 必须在 trap 武装前就位：tmp/ 非 git 事实（新 checkout 可能缺席），
# 缺了它，守卫拒退等前置退出路径的心跳会静默落空——恰是最该留痕的误击场景。
mkdir -p tmp
write_heartbeat() {
    echo "$(date -u +%FT%TZ) exit=${1:-0} base=$BASE" >> "$HEARTBEAT_LOG" 2>/dev/null || true
}
trap 'write_heartbeat $?' EXIT

if [[ "$BASE" == "https://www.weixunchong.com"* && "${ALLOW_PROD_HEALTH_POLL:-0}" != "1" ]]; then
    echo "Refusing to poll production by default. Set ALLOW_PROD_HEALTH_POLL=1 for an intentional production watch."
    exit 2
fi
ONCE=0
if [ "${1:-}" = "--once" ]; then
    ONCE=1
    INTERVAL=0
else
    INTERVAL="${1:-900}"
    # 周期参数校验：非正整数回落默认——`sleep` 收到垃圾值/0 会立即返回，形成热循环。
    if ! [[ "$INTERVAL" =~ ^[0-9]+$ ]] || [ "$INTERVAL" -eq 0 ]; then
        echo "[health-poll] WARN 采样周期参数 '${INTERVAL}' 需为正整数秒，回落默认 900s"
        INTERVAL=900
    fi
fi
LATENCY_THRESHOLD_MS=1000
QUEUE_THRESHOLD=50
DISK_MIN_MB=500

# 关键 URL 与期望 HTTP code（| 分隔多值）
declare -a URLS=(
    "/app/|200|302"
    "/app/login|200|302"
    "/app/orders|200|302"
    "/app/user|200|302"
    "/app/this-is-404-test|404"
)

# Color codes
RED=$'\033[0;31m'
GREEN=$'\033[0;32m'
YELLOW=$'\033[1;33m'
DIM=$'\033[2m'
NC=$'\033[0m'

LOGFILE="tmp/r2-watch-$(date +%Y%m%d).log"
if [ ! -f "$LOGFILE" ]; then
    # header 行后跟 `# base=` 溯源行：行内追加列会破坏既有列序，header 注释是最小改动
    echo "# time,url,http_code,latency_ms,status" > "$LOGFILE"
    echo "# base=$BASE" >> "$LOGFILE"
else
    # 同日文件已存在但 BASE 变了：再追加一条溯源行标记切换点，日内分段可归因。
    last_base=$(grep '^# base=' "$LOGFILE" 2>/dev/null | tail -n 1)
    if [ "$last_base" != "# base=$BASE" ]; then
        echo "# base=$BASE" >> "$LOGFILE"
    fi
fi

# W4-3: 告警收集缓冲区（单次采样内累计，末尾一次发送，避免每 URL 一条出现刷屏）。
# AlertWebhook 自带频控 5min，本脚本仅负责传递。
ALERTS=""
WEBHOOK_BRIDGE="$(dirname "$0")/alert-webhook.php"

echo "${GREEN}[health-poll]${NC} BASE=$BASE INTERVAL=${INTERVAL}s LOG=$LOGFILE"
echo "${DIM}STOP 阈值: latency>${LATENCY_THRESHOLD_MS}ms / queue>${QUEUE_THRESHOLD} / disk<${DISK_MIN_MB}MB${NC}"
echo

sample_url() {
    local path="$1"
    shift
    local expected_codes="$*"

    local result
    result=$(curl -s -o /dev/null -w "%{http_code}|%{time_total}" --max-time 10 "${BASE}${path}" 2>/dev/null)
    # curl fail 时 -w 仍会输出部分内容；保底用 000|0 防解析空字符串
    [ -z "$result" ] && result="000|0"
    # 用 IFS split 取前两段（防御 curl 在 fail path 下产生多 | 段）
    local code time_total _rest
    IFS='|' read -r code time_total _rest <<< "$result"
    [ -z "$time_total" ] && time_total="0"
    local latency_ms
    latency_ms=$(awk "BEGIN{printf \"%d\", $time_total * 1000}")

    # 检查 code 是否在 expected_codes 列表（IFS 分割）
    local ok=0
    for expected in $expected_codes; do
        [ "$code" = "$expected" ] && ok=1 && break
    done

    local status_label
    if [ "$ok" = "1" ] && [ "$latency_ms" -le "$LATENCY_THRESHOLD_MS" ]; then
        status_label="OK"
        printf "  ${GREEN}✔${NC} %-30s HTTP %s  %4dms\n" "$path" "$code" "$latency_ms"
    elif [ "$ok" = "1" ]; then
        status_label="SLOW"
        printf "  ${YELLOW}⚠${NC} %-30s HTTP %s  %4dms  ${YELLOW}(慢于阈值)${NC}\n" "$path" "$code" "$latency_ms"
        ALERTS="${ALERTS}SLOW ${path} HTTP=${code} ${latency_ms}ms (>${LATENCY_THRESHOLD_MS}ms)\n"
    else
        status_label="HTTP_DRIFT"
        printf "  ${RED}✗${NC} %-30s HTTP %s  %4dms  ${RED}(期望 %s)${NC}\n" "$path" "$code" "$latency_ms" "$expected_codes"
        ALERTS="${ALERTS}HTTP_DRIFT ${path} HTTP=${code} (期望 ${expected_codes})\n"
    fi

    echo "$(date -u +%FT%TZ),${path},${code},${latency_ms},${status_label}" >> "$LOGFILE"
}

sample_dashboard() {
    local body
    if [ -n "${HEALTH_TOKEN:-}" ]; then
        body=$(curl -s --max-time 15 -H "X-Health-Token: ${HEALTH_TOKEN}" "${BASE}/app/admin/health.php" 2>/dev/null || printf '')
    else
        body=$(curl -s --max-time 15 "${BASE}/app/admin/health.php" 2>/dev/null || printf '')
    fi

    if [ -z "$body" ]; then
        printf "  ${RED}✗${NC} %-30s ${RED}请求失败 / 空响应${NC}\n" "admin/health.php"
        echo "$(date -u +%FT%TZ),/app/admin/health.php,000,0,REQUEST_FAILED" >> "$LOGFILE"
        ALERTS="${ALERTS}DASHBOARD 请求失败/空响应\n"
        return
    fi

    local status queue disk queue_ok disk_ok
    status=$(echo "$body" | sed -n 's/.*"status"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' | head -1)
    queue=$(echo "$body" | sed -n 's/.*"pending_queue"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p' | head -1)
    disk=$(echo "$body" | sed -n 's/.*"disk_free_mb"[[:space:]]*:[[:space:]]*\([0-9]*\).*/\1/p' | head -1)
    queue_ok=$(echo "$body" | sed -n 's/.*"queue"[[:space:]]*:[[:space:]]*\(true\|false\).*/\1/p' | head -1)
    disk_ok=$(echo "$body" | sed -n 's/.*"disk"[[:space:]]*:[[:space:]]*\(true\|false\).*/\1/p' | head -1)

    local issues=""
    [ "$status" != "ok" ] && issues="$issues status=$status"
    [ -n "$queue" ] && [ "$queue" -gt "$QUEUE_THRESHOLD" ] && issues="$issues queue=$queue"
    [ -n "$disk" ] && [ "$disk" -lt "$DISK_MIN_MB" ] && issues="$issues disk=${disk}MB"
    [ -z "$queue" ] && [ "$queue_ok" = "false" ] && issues="$issues queue=degraded"
    [ -z "$disk" ] && [ "$disk_ok" = "false" ] && issues="$issues disk=degraded"

    local queue_display="${queue:-hidden}"
    local disk_display="hidden"
    [ -n "$disk" ] && disk_display="${disk}MB"

    if [ -z "$issues" ]; then
        printf "  ${GREEN}✔${NC} %-30s status=%s queue=%s disk=%s\n" "admin/health.php" "$status" "$queue_display" "$disk_display"
        echo "$(date -u +%FT%TZ),/app/admin/health.php,200,0,OK_status=${status}_queue=${queue_display}_disk=${disk_display}" >> "$LOGFILE"
    else
        printf "  ${RED}✗${NC} %-30s ${RED}%s${NC}\n" "admin/health.php" "$issues"
        echo "$(date -u +%FT%TZ),/app/admin/health.php,200,0,ALERT${issues// /_}" >> "$LOGFILE"
        ALERTS="${ALERTS}DASHBOARD${issues}\n"
    fi
}

sample_once() {
    echo "${DIM}── $(date '+%F %T %Z') ──${NC}"
    ALERTS=""
    for entry in "${URLS[@]}"; do
        path="${entry%%|*}"
        codes_str="${entry#*|}"
        codes_str="${codes_str//|/ }"
        sample_url "$path" $codes_str
    done
    sample_dashboard

    # W4-3: 本轮采样有异常 → 一次调 webhook（AlertWebhook 内部 5min 频控）
    if [ -n "$ALERTS" ] && [ "${HEALTH_POLL_NOTIFY:-1}" = "1" ] && [ -f "$WEBHOOK_BRIDGE" ]; then
        local msg="微寻宠 health-poll 告警 ($(date '+%F %T'))\n${ALERTS}"
        printf "%b" "$msg" | php "$WEBHOOK_BRIDGE" >/dev/null 2>&1 || true
    fi
    echo
    [ -z "$ALERTS" ]
}

# Trap Ctrl-C
trap 'echo; echo "${YELLOW}[health-poll]${NC} 已停止。日志：$LOGFILE"; exit 0' INT

while true; do
    sample_once
    sample_status=$?
    [ "$ONCE" = "1" ] && exit "$sample_status"
    write_heartbeat "$sample_status"
    sleep "$INTERVAL"
done
