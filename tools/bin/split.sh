#!/usr/bin/env bash
#
# 将 monorepo 各包子树拆分成独立历史，推送到 git@github.com:<owner>/<包>.git
#
# 用法：
#   tools/bin/split.sh [包名 ...]      # 缺省拆分 composer.json repositories 里的全部 path 包
#
# 环境变量：
#   BRANCH      推送目标分支名（默认：当前分支名）
#   FROM        拆分来源 ref（默认：HEAD）
#   REPO_OWNER  GitHub 组织/用户名（默认：kuiper-framework）
#   FORCE       目标分支不是 v* 形式时，设为 1 强制继续
#
# 示例：在开发分支上把 v0.9 内容拆到各仓的 v0.9 分支：
#   BRANCH=v0.9 FROM=origin/v0.9 tools/bin/split.sh
set -euo pipefail

REPO_ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$REPO_ROOT"

REPO_OWNER=${REPO_OWNER:-kuiper-framework}
REPO_BASE=${REPO_BASE:-git@github.com:$REPO_OWNER}
CURRENT_BRANCH=$(git rev-parse --abbrev-ref HEAD)
BRANCH=${BRANCH:-$CURRENT_BRANCH}
FROM=${FROM:-HEAD}

if ! command -v jq >/dev/null; then
    echo "错误：需要 jq 从 composer.json 推导包清单，或手动传入包名参数" >&2
    exit 1
fi
ALL_REPOS=$(jq -r '[.repositories[] | select(.type=="path") | .url] | join(" ")' composer.json)

if [ "$#" -gt 0 ]; then
    REPOS="$*"
else
    REPOS=$ALL_REPOS
fi

if ! [[ $BRANCH =~ ^v?[0-9] ]] && [ "${FORCE:-0}" != "1" ]; then
    echo "错误：目标分支 \"$BRANCH\" 不是版本分支（vN 形式）。" >&2
    echo "确认要推到该分支请加 FORCE=1，或使用 BRANCH=v0.9 指定目标分支" >&2
    exit 1
fi

if uname | grep -q Darwin; then
    SPLITSH=tools/bin/splitsh-lite
else
    SPLITSH=tools/bin/splitsh-lite-linux
fi

split() {
    local pkg=$1 sha
    sha=$("$SPLITSH" --origin="$FROM" --prefix="$pkg" --quiet | tail -1)
    if ! [[ $sha =~ ^[0-9a-f]{40}$ ]]; then
        echo "[$pkg] 拆分失败：splitsh 未返回有效提交（源 $FROM）" >&2
        return 1
    fi
    echo "[$pkg] $FROM -> $sha，推送到 $BRANCH"
    # 拆分是确定性的：同一来源得到的 SHA 相同，-f 只在重放时生效
    git push -f "$REPO_BASE/$pkg.git" "$sha:refs/heads/$BRANCH"
}

FAILED=()
for pkg in $REPOS; do
    if ! split "$pkg"; then
        FAILED+=("$pkg")
    fi
done

if (( ${#FAILED[@]} > 0 )); then
    echo "以下包拆分/推送失败：${FAILED[*]}" >&2
    exit 1
fi
echo "全部完成：${REPOS}"
