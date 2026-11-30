#!/usr/bin/env bash
#
# 从 kuiper-v9 开发仓（单包 src/ 布局）同步各模块的 src/tests 到本仓库的
# monorepo 各包目录。
#
# 用法：
#   tools/sync-from-v9.sh              # 同步全部模块
#   tools/sync-from-v9.sh rpc web      # 只同步指定模块
#   V9_DIR=/path/to/kuiper-v9 tools/sync-from-v9.sh
#
# 同步后需要跑的验证：
#   composer dump-autoload          # psr-4 无变化时可跳过
#   vendor/bin/phpunit              # 全量测试
#   vendor/bin/phpstan analyse      # 静态检查
#
set -euo pipefail

V9="${V9_DIR:-/home/yewenbin/work/kuiper/kuiper-v9}"
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# v9 src/<m> → 本仓库 <pkg>/src ；http 映射到 http-client 包（子目录上移一层）
declare -A MODULE_TO_PKG=(
    [cache]=cache [db]=db [di]=di [event]=event [helper]=helper
    [http]=http-client [logger]=logger [reflection]=reflection
    [resilience]=resilience [rpc]=rpc [serializer]=serializer
    [swoole]=swoole [web]=web [console]=console [otel]=otel [runtime]=runtime
)
# 包间互依赖的 namespace 前缀（用于 composer.json 的 require 推导，见 --deps）
ALL_MODULES=(cache db di event helper http logger reflection resilience rpc serializer swoole web console otel runtime)

if [ "${1:-}" = "--deps" ]; then
    # 只重算各包 composer.json 里对其它 kuiper/* 包的互依赖版本（^0.9）
    python3 - "$REPO_ROOT" <<'PY'
import json, os, re, sys
repo = sys.argv[1]
ns_to_pkg = {
    'kuiper\\cache': 'cache', 'kuiper\\db': 'db', 'kuiper\\di': 'di', 'kuiper\\event': 'event',
    'kuiper\\helper': 'helper', 'kuiper\\http\\client': 'http-client', 'kuiper\\logger': 'logger',
    'kuiper\\otel': 'otel', 'kuiper\\reflection': 'reflection', 'kuiper\\resilience': 'resilience',
    'kuiper\\rpc\\registry': 'rpc-registry', 'kuiper\\rpc': 'rpc', 'kuiper\\serializer': 'serializer',
    'kuiper\\swoole': 'swoole', 'kuiper\\web': 'web', 'kuiper\\jsonrpc': 'jsonrpc',
    'kuiper\\tars': 'tars', 'kuiper\\tracing': 'tracing-client', 'kuiper\\metrics': 'metrics',
    'kuiper\\console': 'console', 'kuiper\\runtime': 'runtime',
}
def ns_to_pkg_of(use):
    best = None
    for ns, pkg in ns_to_pkg.items():
        if use == ns or use.startswith(ns + '\\'):
            if best is None or len(ns) > len(best[0]):
                best = (ns, pkg)
    return best[1] if best else None
for pkg in sorted(ns_to_pkg.values()):
    path = os.path.join(repo, pkg, 'composer.json')
    if not os.path.exists(path):
        continue
    c = json.load(open(path))
    ns = c.get('autoload', {}).get('psr-4', {})
    own = list(ns)[0].rstrip('\\')
    deps = set()
    src = os.path.join(repo, pkg, 'src')
    for root, _, files in os.walk(src):
        for f in files:
            if f.endswith('.php'):
                text = open(os.path.join(root, f), encoding='utf-8', errors='ignore').read()
                for m in re.finditer(r'use (kuiper\\[A-Za-z\\]+)', text):
                    dep = ns_to_pkg_of(m.group(1))
                    if dep and dep != pkg:
                        deps.add(dep)
    req = c.setdefault('require', {})
    for d in sorted(deps):
        req[f'kuiper/{d}'] = '^0.9'
    # 移除不再依赖的 kuiper/* 条目
    for k in list(req):
        if k.startswith('kuiper/') and k[len('kuiper/'):] not in deps:
            del req[k]
    json.dump(c, open(path, 'w'), indent=4, ensure_ascii=False)
    print(f'{pkg}: kuiper/* 依赖 -> {sorted(deps)}')
PY
    exit 0
fi

if [ $# -gt 0 ]; then
    modules=("$@")
else
    modules=("${ALL_MODULES[@]}")
fi

for m in "${modules[@]}"; do
    pkg="${MODULE_TO_PKG[$m]:-}"
    if [ -z "$pkg" ]; then
        echo "未知模块: $m（可选：${!MODULE_TO_PKG[*]}）" >&2
        exit 1
    fi
    if [ ! -d "$V9/src/$m" ]; then
        echo "跳过 $m：$V9/src/$m 不存在" >&2
        continue
    fi
    rm -rf "${REPO_ROOT:?}/${pkg:?}/src"
    mkdir -p "${REPO_ROOT}/${pkg}/src"
    cp -r "$V9/src/${m}/." "${REPO_ROOT}/${pkg}/src/"
    if [ "$m" = "http" ]; then
        # v9 的 namespace 是 kuiper\http\client\，类在 src/http/client/ 下；
        # 发布仓 http-client 包的 psr-4 是 kuiper\http\client\ → http-client/src/，
        # 因此要把 client/ 这一层去掉
        if [ -d "${REPO_ROOT}/${pkg}/src/client" ]; then
            (cd "${REPO_ROOT}/${pkg}/src/client" && find . -type f -name '*.php' -exec cp --parents '{}' ../ \;)
            rm -rf "${REPO_ROOT}/${pkg}/src/client"
        fi
    fi
    if [ -d "$V9/tests/${m//http/http}" ]; then
        rm -rf "${REPO_ROOT:?}/${pkg:?}/tests"
        mkdir -p "${REPO_ROOT}/${pkg}/tests"
        cp -r "$V9/tests/${m}/." "${REPO_ROOT}/${pkg}/tests/"
    fi
    echo "已同步 $m -> $pkg"
done

echo
echo "同步完成。后续验证："
echo "  composer dump-autoload && vendor/bin/phpunit && vendor/bin/phpstan analyse"
