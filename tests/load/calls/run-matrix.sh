#!/usr/bin/env bash
# 1B-10: the scenario matrix behind docs/design/calls-load.md. Needs up.sh and netem-up.sh.
# Each line of out/summary.jsonl is one run. Usage: ./run-matrix.sh [oneone|cdp|group|audio|fallback|reconnect|server ...]
set -uo pipefail
cd "$(dirname "$0")"
mkdir -p out
run() { node clients.mjs "$@" 2>>out/runs.log | tee -a out/summary.jsonl; }
M=${MEASURE:-30}

for part in "${@:-oneone cdp group audio fallback reconnect server}"; do
  for p in $part; do
    case $p in
      oneone) # 1:1 video; the condition is on one participant's link, both directions, after the join
        for net in none loss5 loss15 rtt300 kbps500; do
          run --n 2 --kind video --net $net --via one --measure $M --tag 1to1-$net
        done ;;
      cdp) # the same conditions through Chromium's emulation on both pages, set before the call
        for net in loss15 rtt300 kbps500; do
          run --n 2 --kind video --net $net --via cdp --measure $M --tag cdp-1to1-$net
        done ;;
      group)
        for n in 3 6 9 12 16; do run --n $n --kind video --measure $M --tag group-video-$n; done ;;
      audio)
        for n in 8 12 16 24 32; do run --n $n --kind audio --measure $M --tag group-audio-$n; done ;;
      fallback)
        run --n 4 --kind video --scenario fallback --tag fallback-4 ;;
      reconnect)
        run --n 2 --kind video --scenario reconnect --cuts 5,20,45 --tag reconnect-1to1
        run --n 3 --kind video --scenario reconnect --cuts 5,45 --tag reconnect-group3 ;;
      server)
        node server-load.mjs --calls 50 --group 32 --glare 20 | tee out/server-load.txt ;;
    esac
  done
done
