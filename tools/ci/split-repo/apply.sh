#!/usr/bin/env bash
#
# 把 ci.yml.tmpl 渲染后创建到各拆包仓的 .github/workflows/ci.yml
# （应用脚本——实际推送需 owner 批准后手动执行，见 tools/ci/split-repo/README.md）
#
# 用法：
#   ./apply.sh                             # 默认 DRY-RUN：只列出执行计划，不写任何东西
#   ./apply.sh --apply                     # 真正写入（仍默认跳过已存在与非 v0.9 仓）
#   ./apply.sh --apply --include-legacy    # 允许处理默认分支非 v0.9 的仓（v0.6 老仓）
#   ./apply.sh --apply --force             # 已存在 ci.yml 时覆盖更新
#   ./apply.sh --package console,swoole    # 只处理指定包（逗号分隔）
#
# 参数可组合；--apply 是唯一写入开关，缺省永远只读。
#
# 权限：gh CLI 当前登录身份需对 kuiper-framework/* 各拆包仓有 contents:write
# （org 级 PAT 或 owner 身份）。GITHUB_TOKEN 只对本仓有效，不能用于本脚本。
set -euo pipefail

OWNER=${REPO_OWNER:-kuiper-framework}
DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
TMPL="$DIR/ci.yml.tmpl"
PACKAGES_FILE="$DIR/packages.txt"
TARGET_PATH=".github/workflows/ci.yml"
COMMIT_MSG="ci: add package CI workflow (from monorepo tools/ci/split-repo)"

APPLY=0; FORCE=0; INCLUDE_LEGACY=0; ONLY=""

while [ $# -gt 0 ]; do
    case "$1" in
        --apply)          APPLY=1 ;;
        --force)          FORCE=1 ;;
        --include-legacy) INCLUDE_LEGACY=1 ;;
        --package)        ONLY="${2:?--package 需要包名列表}"; shift ;;
        *) echo "未知参数：$1" >&2; exit 2 ;;
    esac
    shift
done

command -v gh >/dev/null || { echo "错误：需要 gh CLI" >&2; exit 1; }
command -v jq >/dev/null || { echo "错误：需要 jq" >&2; exit 1; }
command -v base64 >/dev/null || { echo "错误：需要 base64" >&2; exit 1; }
[ -f "$TMPL" ] || { echo "错误：模板不存在：$TMPL" >&2; exit 1; }
[ -f "$PACKAGES_FILE" ] || { echo "错误：包清单不存在：$PACKAGES_FILE" >&2; exit 1; }

# 包清单：--package 优先，否则读 packages.txt（跳过空行与注释）
if [ -n "$ONLY" ]; then
    IFS=',' read -r -a TARGETS <<< "$ONLY"
else
    mapfile -t TARGETS < <(grep -vE '^[[:space:]]*(#|$)' "$PACKAGES_FILE")
fi

MODE="DRY-RUN（只列计划，不写入）"
[ "$APPLY" = 1 ] && MODE="APPLY（实际写入）"
[ "$FORCE" = 1 ] && MODE="$MODE + 覆盖已存在"
[ "$INCLUDE_LEGACY" = 1 ] && MODE="$MODE + 含 legacy 仓"
echo "模式：$MODE"
echo "目标：$OWNER/*，共 ${#TARGETS[@]} 个包"
echo ""
echo "包名         默认分支   动作"
echo "------------ ---------- ----------------------------------------------"

CREATED=0; SKIPPED=0; FAILED=0
FAILED_LIST=()

# 注意：gh api 对 404 会把 JSON 错误体打到 stdout（stderr 才是 gh: Not Found），
# --jq 取不到字段时原样输出整个错误对象。因此所有取值都用 grep 白名单过滤，
# 只认合法返回值，错误体一律视为空（而非误当成有效值）。

for pkg in "${TARGETS[@]}"; do
    branch=$(gh api "repos/$OWNER/$pkg" --jq '.default_branch' 2>/dev/null \
        | grep -E '^[A-Za-z0-9._/-]+$' || true)
    if [ -z "$branch" ]; then
        printf "%-12s %-10s 失败：仓库不可达或不存在\n" "$pkg" "?"
        FAILED=$((FAILED + 1)); FAILED_LIST+=("$pkg(仓库不可达)")
        continue
    fi

    # legacy 判定：默认分支非 v0.9* 的仓是 v0.6 时代的旧结构
    # （php >=7.2.5、依赖 ^0.6 线），模板按 v0.9 依赖结构设计，不可直接套用
    case "$branch" in
        v0.9*) legacy=0 ;;
        *)     legacy=1 ;;
    esac
    if [ "$legacy" = 1 ] && [ "$INCLUDE_LEGACY" != 1 ]; then
        printf "%-12s %-10s 跳过（默认分支 %s 非 v0.9，legacy 仓需 --include-legacy）\n" "$pkg" "$branch" "$branch"
        SKIPPED=$((SKIPPED + 1))
        continue
    fi

    # 幂等检查：ci.yml 已存在则跳过（--force 才覆盖）；
    # 只认 40 位十六进制 sha，404 错误体被过滤为空
    existing_sha=$(gh api "repos/$OWNER/$pkg/contents/$TARGET_PATH?ref=$branch" --jq '.sha' 2>/dev/null \
        | grep -E '^[0-9a-f]{40}$' || true)
    if [ -n "$existing_sha" ] && [ "$FORCE" != 1 ]; then
        printf "%-12s %-10s 跳过（ci.yml 已存在，幂等；覆盖需 --force）\n" "$pkg" "$branch"
        SKIPPED=$((SKIPPED + 1))
        continue
    fi
    if [ -n "$existing_sha" ]; then
        verb="覆盖更新（--force）"
    else
        verb="创建 $TARGET_PATH"
    fi
    printf "%-12s %-10s %s\n" "$pkg" "$branch" "$verb"

    if [ "$APPLY" = 1 ]; then
        # 渲染模板（{{PACKAGE}} → 实际包名），base64 后走 contents API
        content=$(sed "s/{{PACKAGE}}/$pkg/g" "$TMPL" | base64 -w0)
        sha_args=()
        [ -n "$existing_sha" ] && sha_args=(-f "sha=$existing_sha")
        if gh api -X PUT "repos/$OWNER/$pkg/contents/$TARGET_PATH" \
            -f message="$COMMIT_MSG" \
            -f content="$content" \
            -f branch="$branch" \
            "${sha_args[@]}" \
            --jq '.commit.sha' >/dev/null 2>&1; then
            echo "             -> 已写入 $pkg@$branch"
            CREATED=$((CREATED + 1))
        else
            echo "             -> 写入失败（检查 token 的 contents:write 权限）"
            FAILED=$((FAILED + 1)); FAILED_LIST+=("$pkg(写入失败)")
        fi
    fi
done

echo ""
if [ "$APPLY" = 1 ]; then
    echo "完成：写入 $CREATED，跳过 $SKIPPED，失败 $FAILED"
else
    echo "DRY-RUN 结束：以上为执行计划，未写入任何仓库。加 --apply 才会真正写入。"
fi
if [ "$FAILED" -gt 0 ]; then
    echo "失败清单：${FAILED_LIST[*]}" >&2
    exit 1
fi
exit 0
