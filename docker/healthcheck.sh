#!/bin/bash
# web: inloggningssidan svarar. worker: senaste körningen är högst 5 minuter gammal.
ROLE=$(cat /tmp/helpdesk-role 2>/dev/null || echo web)

case "$ROLE" in
    web)
        curl -fsS -o /dev/null --max-time 8 http://127.0.0.1/login.php
        ;;
    worker)
        BEAT=$(cat /tmp/helpdesk-worker-beat 2>/dev/null || echo 0)
        [ $(( $(date +%s) - BEAT )) -lt 300 ]
        ;;
    *)
        exit 0
        ;;
esac
