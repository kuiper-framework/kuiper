#!/usr/bin/env bash
#
# 本地生成 phpDocumentor API 参考文档（配置见 tools/phpdoc.dist.xml，输出 docs/build/api/）。
#
# 产物目录已 gitignore，不进 git；API 站点整合后续再议（详见
# docs/reviews/api-docs-phpdocumentor-2026-12-04.md）。
#
# phpDocumentor 本体不入库（本仓库 composer.lock 不入库的策略同样适用于它），
# 按以下顺序探测可执行文件：
#   1. 环境变量 PHPDOC 指定的路径
#   2. PATH 上的 phpDocumentor
#   3. tools/bin/.phpdocumentor/vendor/bin/phpDocumentor（composer create-project 本地副本）
#
# 用法：
#   tools/bin/generate-phpdoc.sh            # 生成（探测不到则退出并给出安装命令）
#   tools/bin/generate-phpdoc.sh --install  # 探测不到时先 composer create-project 安装
set -euo pipefail

REPO_ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$REPO_ROOT"

LOCAL_BIN="$REPO_ROOT/tools/bin/.phpdocumentor/vendor/bin/phpDocumentor"

find_phpdoc() {
    if [ -n "${PHPDOC:-}" ] && [ -x "$PHPDOC" ]; then
        echo "$PHPDOC"
        return 0
    fi
    if command -v phpDocumentor >/dev/null 2>&1; then
        command -v phpDocumentor
        return 0
    fi
    if [ -x "$LOCAL_BIN" ]; then
        echo "$LOCAL_BIN"
        return 0
    fi
    return 1
}

if ! PHPDOC_BIN=$(find_phpdoc); then
    echo "错误：找不到 phpDocumentor。安装方式（二选一）：" >&2
    echo "  tools/bin/generate-phpdoc.sh --install" >&2
    echo "  # 或手动安装到 tools/bin/.phpdocumentor/：" >&2
    echo "  composer create-project --no-dev phpdocumentor/phpdocumentor tools/bin/.phpdocumentor" >&2
    exit 1
fi

echo "使用 phpDocumentor: $PHPDOC_BIN"
mkdir -p docs/build
# 配置里的相对路径（../cache/src、../docs/build/api）以配置文件所在目录为基准，
# 因此切到 tools/ 执行：无论 phpDocumentor 按配置目录还是按 CWD 解析都成立
cd "$REPO_ROOT/tools"
"$PHPDOC_BIN" --config phpdoc.dist.xml
echo ""
echo "完成：docs/build/api/index.html"
