# Kuiper monorepo 常用任务
#
# 执行 `just` 或 `just --list` 查看全部任务；`just <recipe> --help` 查看参数。

set shell := ["bash", "-uc"]

# 列出全部任务
default:
    @just --list

# ---------------------------------------------------------------- 测试

# 全量测试（lint + phpunit）
test:
    composer test

# 仅单元测试
test-unit:
    composer test:unit

# 集成测试（无 DB/Redis/Swoole 环境时用例自行 skip）
test-integration:
    composer test:integration

# 启动本地集成测试容器（MySQL 23306 / PG 25432 / Redis 26379，凭据见 tests/integration/*/docker-compose.yml）
integration-up:
    #!/usr/bin/env bash
    set -euo pipefail
    docker compose -f tests/integration/db/docker-compose.yml up -d --wait
    # 端口已有可用 Redis（如手工起的测试实例）则直接复用，避免端口冲突
    if redis-cli -p "${KUIPER_TEST_REDIS_PORT:-26379}" ping 2>/dev/null | grep -q PONG; then
        echo "复用已在 127.0.0.1:${KUIPER_TEST_REDIS_PORT:-26379} 运行的 Redis"
    else
        docker compose -f tests/integration/cache/docker-compose.yml up -d --wait
    fi

# 停止并移除本地集成测试容器
integration-down:
    docker compose -f tests/integration/db/docker-compose.yml down
    docker compose -f tests/integration/cache/docker-compose.yml down

# 本地真实 DB/Redis 集成测试一键化：起容器 → 注入 KUIPER_TEST_* 环境变量 → 跑全量 integration
test-integration-local:
    #!/usr/bin/env bash
    set -euo pipefail
    just integration-up
    export KUIPER_TEST_MYSQL_DSN='mysql:dbname=kuiper_test;host=127.0.0.1;port=23306;charset=utf8mb4'
    export KUIPER_TEST_MYSQL_USER=root
    export KUIPER_TEST_MYSQL_PASS="${KUIPER_TEST_MYSQL_PASS:-root}"
    export KUIPER_TEST_PGSQL_DSN='pgsql:dbname=kuiper_test;host=127.0.0.1;port=25432'
    export KUIPER_TEST_PGSQL_USER=postgres
    export KUIPER_TEST_PGSQL_PASS="${KUIPER_TEST_PGSQL_PASS:-kuiper_test}"
    export KUIPER_TEST_REDIS_HOST=127.0.0.1
    export KUIPER_TEST_REDIS_PORT="${KUIPER_TEST_REDIS_PORT:-26379}"
    vendor/bin/phpunit --testsuite integration --no-coverage

# 不加载 Swoole 扩展跑单元测试
test-without-swoole:
    composer test:without-swoole

# 带覆盖率报告
test-coverage:
    composer test:coverage

# 单个测试文件：just test-file di/tests/ConfigurationTest.php
test-file path:
    ./vendor/bin/phpunit --no-coverage {{path}}

# 按方法名过滤：just test-filter testMethodName [测试路径]
test-filter name path="":
    ./vendor/bin/phpunit --no-coverage --filter {{name}} {{path}}

# ---------------------------------------------------------------- 代码质量

# PHPStan 静态检查（level 9，覆盖各包 src/）
lint:
    composer lint

# 代码风格检查（不修改文件）
cs:
    ./vendor/bin/php-cs-fixer fix --dry-run --diff

# 自动修复代码风格
fix:
    composer fix

# 重新生成 autoload（新增/删除包后执行）
autoload:
    composer dump-autoload

# 启用仓库内 git hooks：提交前自动补 docreader 头部 + php-cs-fixer
hooks:
    git config core.hooksPath .githooks
    @echo "已启用 .githooks/pre-commit（git config core.hooksPath）"

# 同步根 composer.json（autoload / 配置清单以各包 composer.json 为源）
composer-sync:
    php bin/composer-json-fixer

# 同步 + 规范化：按 composer schema 排顶层键序、排序 require/require-dev/keywords/psr-4（根与所有子包）
composer-normalize:
    php bin/composer-json-fixer --normalize

# 校验根 composer.json 与各包是否一致且已规范化（CI 用，不一致则失败）
composer-check:
    php bin/composer-json-fixer --check

# 发布前校验：静态检查 + 风格检查 + composer 同步校验 + 全量测试
verify: lint cs composer-check test

# ---------------------------------------------------------------- 性能基准

# 跑性能基准（默认全部三条路径；可选 proxy|di|cache 单路径），结果写 benchmarks/results/
bench path='':
    php benchmarks/run_all.php {{path}}

# 跑基准并与 benchmarks/baseline.json 对比（偏差超 ±THRESHOLD% 标红，退出码 2 表示有回归）
bench-compare path='' threshold='20':
    php benchmarks/compare.php {{ if path == '' { '' } else { '--path ' + path } }} --threshold {{threshold}}

# 跑全部基准并刷新 baseline.json 基线快照（有意重新记录基线时使用）
bench-write-baseline:
    php benchmarks/run_all.php --write-baseline

# ---------------------------------------------------------------- 文档

# 本地起 VitePress 文档站
docs-dev:
    composer docs:dev

# 构建静态文档站
docs-build:
    composer docs:build

# 生成 API 文档（依赖 scripts/generate-api-docs.php，目前仅存在于 v0.9 源仓）
docs-api:
    composer docs:api

# ---------------------------------------------------------------- 发布

# 列出参与拆包的包（来自根 composer.json 的 path repositories）
packages:
    @jq -r '[.repositories[] | select(.type=="path") | .url] | join(" ")' composer.json

# 拆分当前 HEAD 并推送到各拆包仓（分支用 BRANCH 环境变量，默认 v0.9）
# 示例：just split rpc web
split *packages:
    BRANCH=${BRANCH:-v0.9} bin/split.sh {{packages}}

# 给各拆包仓打 tag（分支用 BRANCH 环境变量，默认 v0.9；要求 HEAD 已打版本 tag）
# 同一版本号需重发时加 RETAG=1（删除旧 tag 后重打）
release *packages:
    BRANCH=${BRANCH:-v0.9} bin/release.sh {{packages}}

# 在 monorepo 当前 HEAD 打版本 tag
tag version:
    git tag {{version}}

# 完整发布：校验 → 打 tag → 拆分推送 → 拆包仓打 tag；示例：just publish v0.9.0
publish version *packages: verify
    @if [ -n "$(git status --porcelain)" ]; then echo "错误：工作区不干净，请先提交改动"; exit 1; fi
    @if git rev-parse -q --verify "refs/tags/{{version}}" >/dev/null; then echo "错误：tag {{version}} 已存在"; exit 1; fi
    git tag {{version}}
    BRANCH=${BRANCH:-v0.9} bin/split.sh {{packages}}
    BRANCH=${BRANCH:-v0.9} bin/release.sh {{packages}}
    @echo ""
    @echo "发布完成：{{version}}（分支 ${BRANCH:-v0.9}）。packagist 通常数分钟内完成抓取。"
