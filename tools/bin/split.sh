#!/usr/bin/env bash
#
# 将 monorepo 各包子树拆分成独立历史，推送到 git@github.com:<owner>/<包>.git
#
# 用法：
#   tools/bin/split.sh [包名 ...]      # 缺省拆分 composer.json repositories 里的全部 path 包
#
# 环境变量：
#   BRANCH      推送目标分支名（默认：当前分支名）
#   FROM        拆分来源 ref（默认：HEAD）。splitsh-lite v1.0.1 的 --origin 只接受
#               HEAD、refs/heads/<本地分支>、origin/<远端跟踪分支>（含 "/" 的引用名）；
#               裸分支名（v0.9）、裸提交 SHA 会报 "The origin is not a valid Git reference"，
#               引用不存在则报 "Bad revision for origin: revspec '…' not found"
#   REPO_OWNER  GitHub 组织/用户名（默认：kuiper-framework）
#   FORCE       目标分支不是 v* 形式时，设为 1 强制继续
#   DRY_RUN     设为 1 时只做本地拆分与 LICENSE 提交，不推送（验证用）
#
# 拆分结果会在 splitsh 生成的子树提交之上再追加一个只含根 LICENSE 的提交，
# 推送的是这个新提交（子树本身不含根 LICENSE）。
#
# 本地验证需在普通 clone 里执行：splitsh 在 git worktree（.git 是 gitdir 指针文件）下
# 会报 "could not find repository from '.'"。CI 为完整 clone，不受影响。
#
# 示例：在开发分支上把 v0.9 内容拆到各仓的 v0.9 分支（refs/heads/v0.9 需为本地分支，
#       或用 origin/v0.9 指向已 fetch 的远端跟踪分支）：
#   BRANCH=v0.9 FROM=refs/heads/v0.9 tools/bin/split.sh
# 示例：本地验证，不推送
#   DRY_RUN=1 BRANCH=v0.9 FROM=refs/heads/v0.9 tools/bin/split.sh task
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

# LICENSE 提交的固定身份与信息：全部常量 + 源 ref 的 committer 时间，
# 保证同一来源重复拆分产出完全相同的 SHA（与 splitsh 的确定性一致）。
# 修改这三项会改变该提交的 SHA。
LICENSE_COMMIT_MSG="chore: add LICENSE"
LICENSE_COMMIT_NAME="Kuiper Framework"
LICENSE_COMMIT_EMAIL="kuiper-framework@users.noreply.github.com"

WORK_DIR=$(mktemp -d /tmp/kuiper-split.XXXXXX)
trap 'rm -rf "$WORK_DIR"' EXIT

split() {
    local pkg=$1 from_sha sha license_blob base_tree tree license_commit target commit_date index_file
    from_sha=$(git rev-parse --verify "$FROM^{commit}")
    sha=$("$SPLITSH" --origin="$FROM" --prefix="$pkg" --quiet | tail -1)
    if ! [[ $sha =~ ^[0-9a-f]{40}$ ]]; then
        echo "[$pkg] 拆分失败：splitsh 未返回有效提交（源 $FROM）" >&2
        return 1
    fi

    # 子树里没有根 LICENSE：在拆分提交之上追加一个只含 LICENSE 的提交。
    # 内容直接取引用源 ref 的根 LICENSE blob（与该来源的 LICENSE 逐字一致）。
    if ! license_blob=$(git rev-parse --verify "$from_sha:LICENSE" 2>/dev/null); then
        echo "[$pkg] 拆分失败：源 $FROM 中找不到根 LICENSE" >&2
        return 1
    fi
    base_tree=$(git rev-parse "$sha^{tree}")
    index_file="$WORK_DIR/$pkg.index"
    GIT_INDEX_FILE="$index_file" git read-tree "$sha"
    GIT_INDEX_FILE="$index_file" git update-index --add --cacheinfo "100644,$license_blob,LICENSE"
    tree=$(GIT_INDEX_FILE="$index_file" git write-tree)
    rm -f "$index_file"

    target=$sha
    if [ "$tree" != "$base_tree" ]; then
        commit_date=$(git show -s --format=%cI "$from_sha")
        license_commit=$(
            GIT_AUTHOR_NAME="$LICENSE_COMMIT_NAME" GIT_AUTHOR_EMAIL="$LICENSE_COMMIT_EMAIL" \
            GIT_AUTHOR_DATE="$commit_date" \
            GIT_COMMITTER_NAME="$LICENSE_COMMIT_NAME" GIT_COMMITTER_EMAIL="$LICENSE_COMMIT_EMAIL" \
            GIT_COMMITTER_DATE="$commit_date" \
            git -c commit.gpgsign=false commit-tree "$tree" -p "$sha" <<<"$LICENSE_COMMIT_MSG"
        )
        target=$license_commit
    fi

    echo "[$pkg] $FROM -> $sha，追加 LICENSE 提交 -> $target，推送到 $BRANCH"
    if [ "${DRY_RUN:-0}" = "1" ]; then
        echo "[$pkg] DRY_RUN=1：仅本地拆分，未推送到 $REPO_BASE/$pkg.git"
        return 0
    fi
    # 拆分是确定性的：同一来源得到的 SHA 相同，-f 只在重放时生效
    git push -f "$REPO_BASE/$pkg.git" "$target:refs/heads/$BRANCH"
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
