#!/usr/bin/env bash
#
# 给各拆包仓库打版本 tag 并推送。
#
# 前置：monorepo 当前 HEAD 已打版本号 tag（例如 git tag v0.9.0），
#       且已用 tools/bin/split.sh 推送过对应分支。
#       tag 打在拆包仓目标分支的分支头上（即 split.sh 追加 LICENSE 提交后的提交），
#       本脚本不引用任何拆分时的 SHA，因此无需随 split.sh 改动调整。
#
# 用法：
#   tools/bin/release.sh [包名 ...]     # 缺省处理 composer.json repositories 里的全部 path 包
#
# 环境变量：
#   BRANCH      拆包仓库上要打 tag 的分支（默认：当前分支名）
#   REPO_OWNER  GitHub 组织/用户名（默认：kuiper-framework）
#   RETAG       设为 1 时，若版本 tag 已存在于其它提交上，删除本地与远端旧 tag 后重打
#               （默认跳过，不移动已发布的 tag）
#
# 示例：
#   tools/bin/release.sh                 # 全部包
#   tools/bin/release.sh rpc web         # 只发指定包
#   RETAG=1 tools/bin/release.sh rpc     # v0.9 未稳定、同一版本号重发
set -euo pipefail

REPO_ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$REPO_ROOT"

NOW=$(date +%s)
REPO_OWNER=${REPO_OWNER:-kuiper-framework}
REPO_BASE=${REPO_BASE:-git@github.com:$REPO_OWNER}
CURRENT_BRANCH=$(git rev-parse --abbrev-ref HEAD)
BRANCH=${BRANCH:-$CURRENT_BRANCH}
RETAG=${RETAG:-0}

VERSION=$(git tag --points-at HEAD --sort -version:refname)
VERSION=${VERSION%%$'\n'*}
if [[ -z $VERSION ]]; then
    echo "错误：monorepo 当前 HEAD 没有版本号 tag，请先执行 git tag v0.9.0" >&2
    exit 1
fi
# 统一加 v 前缀
if [[ $VERSION != v* ]]; then
    VERSION="v$VERSION"
fi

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

if ! [[ $BRANCH =~ ^v?[0-9] ]]; then
    echo "错误：要在拆包仓库打 tag 的分支 \"$BRANCH\" 不是版本分支（vN 形式）。" >&2
    echo "请切到版本分支运行，或用 BRANCH=v0.9 显式指定" >&2
    exit 1
fi

TMP_DIR=$(mktemp -d /tmp/kuiper-release.XXXXXX)
trap 'rm -rf "$TMP_DIR"' EXIT

FAILED=()
for REMOTE in $REPOS; do
    echo ""
    echo "=== Releasing $REMOTE@$BRANCH (tag $VERSION)"
    DIR="$TMP_DIR/$REMOTE"
    if ! git clone --quiet --branch "$BRANCH" "$REPO_BASE/$REMOTE.git" "$DIR"; then
        echo "[$REMOTE] 失败：仓库不存在或没有分支 $BRANCH" >&2
        FAILED+=("$REMOTE")
        continue
    fi

    HEAD_TAGS=$(git -C "$DIR" tag --points-at HEAD)
    # 分支头已经是目标 tag，无需处理
    if [[ $'\n'$HEAD_TAGS$'\n' == *$'\n'"$VERSION"$'\n'* ]]; then
        echo "[$REMOTE] 分支头已是 $VERSION，跳过"
        continue
    fi
    # 分支头已有其它 tag：包内容与上个版本相同（split 提交 SHA 未变），
    # 属"内容未变的新版本"，在同一提交上补打目标 tag 即可
    if [[ -n $HEAD_TAGS ]]; then
        echo "[$REMOTE] 分支头已有其它 tag（$(echo "$HEAD_TAGS" | tr '\n' ' ')），在同一提交上补打 $VERSION"
    fi

    if git -C "$DIR" rev-parse -q --verify "refs/tags/$VERSION" >/dev/null; then
        if [ "$RETAG" != "1" ]; then
            echo "[$REMOTE] 跳过：$VERSION 已存在于其它提交（RETAG=1 可删除重打）" >&2
            FAILED+=("$REMOTE")
            continue
        fi
        echo "[$REMOTE] $VERSION 已存在，删除旧 tag 后重打"
        git -C "$DIR" tag -d "$VERSION"
        git -C "$DIR" push --quiet origin --delete "refs/tags/$VERSION" || true
    fi

    git -C "$DIR" tag "$VERSION"
    if git -C "$DIR" push --quiet origin "refs/tags/$VERSION"; then
        echo "[$REMOTE] 已推送 tag $VERSION"
    else
        echo "[$REMOTE] 推送 tag 失败" >&2
        FAILED+=("$REMOTE")
    fi
done

echo ""
if (( ${#FAILED[@]} > 0 )); then
    echo "以下仓库未成功发布：${FAILED[*]}" >&2
    exit 1
fi
echo "全部发布完成（tag $VERSION），耗时 $(( $(date +%s) - NOW )) 秒"
