# Adds `include <inc>;` after the server_name line of the TLS server block for <host>.
# Usage: awk -v host=app.gocha.ai -v inc=/etc/nginx/snippets/x.conf -f nginx-add-include.awk site
# Every other line is printed unchanged. Exit code 3 when no such block exists.

function braces(line,    copy, opened, closed) {
  copy = line
  sub(/#.*/, "", copy)
  opened = gsub(/\{/, "", copy)
  closed = gsub(/\}/, "", copy)
  return opened - closed
}

function flush(    i, indent) {
  for (i = 1; i <= n; i++) {
    print buf[i]
    if (!done && has_ssl && i == name_line) {
      indent = buf[i]
      sub(/[^ \t].*/, "", indent)
      print indent "include " inc ";"
      inserted = 1
    }
  }
  if (inserted) {
    done = 1
  }
  n = 0
  name_line = 0
  has_ssl = 0
  inserted = 0
}

BEGIN {
  pattern = host
  gsub(/\./, "\\.", pattern)
  name_re = "^[ \t]*server_name[ \t]+([^;#]*[ \t])?" pattern "[ \t]*(;|[ \t])"
  depth = 0
  in_server = 0
  done = 0
}

{
  if (!in_server && depth == 0 && $0 ~ /^[ \t]*server[ \t]*\{/) {
    in_server = 1
    n = 0
  }
  if (in_server) {
    buf[++n] = $0
    if ($0 ~ name_re && name_line == 0) {
      name_line = n
    }
    if ($0 ~ /^[ \t]*listen[ \t][^;#]*443/) {
      has_ssl = 1
    }
    depth += braces($0)
    if (depth == 0) {
      in_server = 0
      flush()
    }
    next
  }
  depth += braces($0)
  print
}

END {
  if (in_server) {
    flush()
  }
  if (!done) {
    exit 3
  }
}
