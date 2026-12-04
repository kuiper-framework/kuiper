<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\runtime;

use Composer\Autoload\ClassLoader;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilder;
use kuiper\di\ContainerRegistry;
use kuiper\helper\ComposerJson;
use kuiper\helper\Config;

use function kuiper\helper\describe_error;
use function kuiper\helper\env;
use function kuiper\helper\env_bool;

use kuiper\logger\LoggerConfiguration;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface as PsrEventDispatcher;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Runtime\GenericRuntime;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

/**
 * A runtime for Kuiper applications.
 *
 * Supports console applications, PSR-15 HTTP handlers (php-fpm / php -S)
 * and FrankenPHP worker mode.
 *
 * `.env` 默认加载：symfony/dotenv 是 kuiper/runtime 的硬依赖（不再是
 * require-dev），构造时由父类 SymfonyRuntime 读取 `<project_dir>/.env`；
 * **文件不存在时静默跳过**（dotenv 硬依赖前的行为，见 tolerateMissingDotenv()）。
 * 关闭方式（测试或配置全部来自命令行/环境时）：
 *  - `disable_dotenv: true` —— 跳过 .env；
 *  - `dotenv_path: 'config.env'` —— 换 .env 文件名（不存在同样静默跳过）；
 *  - `dotenv_extra_paths` / `dotenv_overload` / `use_putenv` —— 追加文件（缺失的
 *    静默跳过）、覆盖已存在的变量、写回 putenv()（都不推荐用于生产）。
 * `APP_ENV` / `APP_DEBUG` 由 .env 提供时以 .env 为准（`dotenv_overload` 才反过来）。
 *
 * @phpstan-type RuntimeOptions array{
 *   debug?: ?bool,
 *   env?: ?string,
 *   disable_dotenv?: ?bool,
 *   project_dir?: ?string,
 *   prod_envs?: ?string[],
 *   dotenv_path?: ?string,
 *   test_envs?: ?string[],
 *   use_putenv?: ?bool,
 *   runtimes?: ?array<class-string, GenericRuntime>,
 *   error_handler?: string|false,
 *   env_var_name?: string,
 *   debug_var_name?: string,
 *   project_dir_var?: string|false,
 *   dotenv_overload?: ?bool,
 *   dotenv_extra_paths?: ?string[],
 *   worker_loop_max?: int,
 * }
 *
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
class Runtime extends SymfonyRuntime
{
    public const MODE_SWOOLE = 'swoole';

    public const MODE_FRANKENPHP = 'frankenphp';

    private ?ContainerInterface $container = null;

    /**
     * 运行时选项全量透传给 SymfonyRuntime，project_dir 等键在 getBasePath() 中读取.
     *
     * @param RuntimeOptions $options
     */
    public function __construct(array $options = [])
    {
        // Symfony Runtime 7.4 起原生支持 project_dir_var 选项：把 project_dir
        // 暴露成 $_SERVER/$_ENV 环境变量（默认名 APP_PROJECT_DIR）。
        // 旧版本（6.4~7.3）完全忽略该选项，这里只在旧版本补齐同样的行为；
        // 7.4+ 原生路径也是在 dotenv 之前赋值，语义一致，无需重复
        if (isset($options['project_dir']) && $projectDirVar = $options['project_dir_var'] ?? 'APP_PROJECT_DIR') {
            if (self::isLegacySymfonyRuntime()) {
                $_SERVER[$projectDirVar] = $_ENV[$projectDirVar] = $options['project_dir'];
                if ($options['use_putenv'] ?? false) {
                    putenv($projectDirVar.'='.$options['project_dir']);
                }
            }
        }

        $options = self::tolerateMissingDotenv($options);

        parent::__construct($options);
    }

    /**
     * 项目缺 .env 时静默跳过加载，恢复 dotenv 成为硬依赖之前的行为.
     *
     * 父类 SymfonyRuntime 只要 `project_dir` 存在且 dotenv 未禁用，就无条件
     * `Dotenv::bootEnv()` 加载主文件：主文件与其 `.dist` 都缺失时 `doLoad()`
     * 直接抛 PathException（`Dotenv.php` 的 `!is_readable($path)` 分支），
     * dotenv_extra_paths 走 `Dotenv::load()` 对缺失文件同样抛错——全新项目
     * 按快速开始的步骤启动直接开箱 Fatal。这里在把选项交给父类之前探测：
     *
     *  - `dotenv_extra_paths`：剔除不存在的路径（父类会无条件拼 project_dir
     *    前缀再加载，探测用同一拼接规则；全被剔除后父类对空数组本就不加载）；
     *  - 主文件：`.env` / `.env.dist` / `.env.local.php`（编译优化文件）任一存在
     *    就原样交给父类——它对 `.env.local`、`.env.{env}` 等变体均有 is_file
     *    守卫，不会再抛 PathException；
     *  - 三者都缺失：置 `disable_dotenv` 让父类走非 dotenv 分支（它在该分支
     *    补 `APP_ENV`/`APP_DEBUG` 默认值，与旧版「无 .env 静默跳过」一致），
     *    extra_paths 里仍存在的文件改由这里以与父类相同的配置自行加载。
     *
     * @param RuntimeOptions $options
     *
     * @return RuntimeOptions
     */
    private static function tolerateMissingDotenv(array $options): array
    {
        // 与 SymfonyRuntime dotenv 块的执行条件对齐：禁用 dotenv、缺 project_dir、
        // 或 dotenv 未安装（Internal\MissingDotenv 占位类已加载）时父类本来
        // 就不会加载，无需探测
        if (!empty($options['disable_dotenv'])
            || !isset($options['project_dir'])
            || class_exists(\Symfony\Component\Runtime\Internal\MissingDotenv::class, false)) {
            return $options;
        }

        $projectDir = $options['project_dir'];

        $extraPaths = \is_array($options['dotenv_extra_paths'] ?? null)
            ? array_values(array_filter(
                $options['dotenv_extra_paths'],
                static fn (string $path): bool => is_file($projectDir.'/'.$path)
            ))
            : [];

        $mainPath = $projectDir.'/'.($options['dotenv_path'] ?? '.env');
        if (is_file($mainPath) || is_file($mainPath.'.dist') || is_file($mainPath.'.local.php')) {
            // 主 .env 存在：交给父类加载。但 dotenv_extra_paths 是 symfony/runtime
            // 7.x 起才有的选项——6.4 静默忽略未知选项，旧版需要自行加载存留的
            // extra paths（与 project_dir_var 的旧版补齐模式一致）
            if (self::isLegacySymfonyRuntime() && $extraPaths) {
                self::loadDotenvFiles($options, $projectDir, $extraPaths);
                unset($options['dotenv_extra_paths']);
            }

            return $options;
        }

        if ($extraPaths) {
            self::loadDotenvFiles($options, $projectDir, $extraPaths);
        }

        $options['disable_dotenv'] = true;
        unset($options['dotenv_extra_paths']);

        return $options;
    }

    /**
     * 自行加载 dotenv 文件（旧版 runtime 的 extra_paths 补齐、主文件缺失时的兜底）.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $paths   已确认存在的文件路径（相对 project_dir）
     */
    private static function loadDotenvFiles(array $options, string $projectDir, array $paths): void
    {
        $envVarName = \is_string($options['env_var_name'] ?? null) ? $options['env_var_name'] : 'APP_ENV';
        $debugVarName = \is_string($options['debug_var_name'] ?? null) ? $options['debug_var_name'] : 'APP_DEBUG';
        $dotenv = (new Dotenv($envVarName, $debugVarName))
            ->setProdEnvs(\is_array($options['prod_envs'] ?? null) ? $options['prod_envs'] : ['prod'])
            ->usePutenv(true === ($options['use_putenv'] ?? false));

        $absolute = array_map(
            static fn (string $path): string => rtrim($projectDir, '/').'/'.$path,
            $paths
        );

        if ($options['dotenv_overload'] ?? false) {
            $dotenv->overload(...$absolute);
        } else {
            $dotenv->load(...$absolute);
        }
    }

    /**
     * 是否为缺少 project_dir_var 原生支持的旧版 symfony/runtime（< 7.4）.
     */
    private static function isLegacySymfonyRuntime(): bool
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return true;
        }

        return version_compare((string) \Composer\InstalledVersions::getPrettyVersion('symfony/runtime'), '7.4', '<');
    }

    public function getContainer(): ContainerInterface
    {
        if (null === $this->container) {
            $this->container = $this->createContainer();
        }

        return $this->container;
    }

    /**
     * 启动模式，可通过环境变量 SERVER_MODE 指定：
     * - `swoole`：Swoole HTTP 服务器（需 ext-swoole）
     * - `frankenphp`：FrankenPHP worker 模式
     * - `php` 或未设置：普通 PHP SAPI（php -S / php-fpm），FrankenPHP worker 自动识别。
     */
    public function getRunner(?object $application): RunnerInterface
    {
        if ($application instanceof RequestHandlerInterface) {
            $mode = strtolower(trim((string) (env('SERVER_MODE', '') ?? '')));
            if (!in_array($mode, ['', 'php', self::MODE_SWOOLE, self::MODE_FRANKENPHP], true)) {
                throw new \InvalidArgumentException(sprintf('Unknown SERVER_MODE "%s", expected one of: php, swoole, frankenphp', $mode));
            }

            if (self::MODE_SWOOLE === $mode) {
                // 事件分发器由 worker 内的 applicationFactory 一并提供（必须与 handler 同容器）
                // 服务器扩展点（如 task worker）从主进程容器探测：组件可选安装，
                // runtime 不硬依赖（未安装/未启用时 runner 行为与不探测完全一致）
                return new SwooleHttpRunner($this->createApplicationFactory($application), $this->findSwooleServerExtension());
            }

            // 先判断运行模式：环境不对时直接说明原因，
            // 不要先创建请求构造器（它要求容器里有 PSR-17 工厂），
            // 否则用户看到的会是 "PSR-17 factories are not available"
            $isFrankenPhpWorker = self::MODE_FRANKENPHP === $mode
                || (bool) ($_SERVER['FRANKENPHP_WORKER'] ?? $_ENV['FRANKENPHP_WORKER'] ?? false);
            if ($isFrankenPhpWorker && !function_exists('frankenphp_handle_request')) {
                // SERVER_MODE=frankenphp 与 FRANKENPHP_WORKER 自动识别两条路径
                // 失败时机一致（都在创建请求构造器之前）、错误信息同款：
                // 前缀区分触发方式，便于用户定位是哪个配置没生效
                throw new \RuntimeException(sprintf('%s 需要在 FrankenPHP worker 模式下运行（frankenphp_handle_request() 不可用）', self::MODE_FRANKENPHP === $mode ? 'SERVER_MODE=frankenphp' : 'FRANKENPHP_WORKER=1'));
            }

            $requestCreator = $this->createServerRequestCreator();

            if ($isFrankenPhpWorker) {
                $loopMax = $_SERVER['FRANKENPHP_LOOP_MAX'] ?? $_ENV['FRANKENPHP_LOOP_MAX'] ?? 500;
                if (!is_numeric($loopMax)) {
                    $loopMax = 500;
                }

                return new FrankenPhpWorkerRunner(
                    $application,
                    $requestCreator,
                    (int) $loopMax,
                    $this->createEventDispatcher()
                );
            }

            return new Psr15Runner($application, $requestCreator, $this->createEventDispatcher());
        }

        return parent::getRunner($application);
    }

    /**
     * 在 worker 进程内重新构建容器和请求处理器.
     *
     * Swoole 使用 fork 启动 worker，主进程里已经建立的连接会被复制到各 worker，
     * 因此 handler 必须在 onWorkerStart 中重新创建。
     *
     * 如果该 handler 只是工厂方法 new 出来的对象、容器里没有对应定义，
     * 则退回使用主进程已经创建好的实例（fork 副本），保证至少可运行。
     *
     * @return \Closure(): array{0: RequestHandlerInterface, 1: ServerRequestCreator, 2: ?PsrEventDispatcher, 3: ContainerInterface}
     */
    private function createApplicationFactory(RequestHandlerInterface $application): \Closure
    {
        $applicationClass = $application::class;

        return function () use ($applicationClass, $application): array {
            // 容器构建失败必须暴露，不能回退到 fork 前的主进程容器（会复用已建立的连接）
            $container = $this->buildContainer();

            // 匿名类无法按类名重建，只能使用 fork 副本
            if (str_contains($applicationClass, '@anonymous')) {
                return [$application, $this->createServerRequestCreator($container), $this->createEventDispatcherFrom($container), $container];
            }

            try {
                // 入口分发器优先：装了 rpc 包的容器里 MappedRequestHandler 就是
                // 框架组装的统一入口（/rpc 前缀分发给 JSON-RPC，其余落到 web
                // handler 兜底）。WebConfiguration 的 requestHandler #[Bean] 按
                // bean 命名规则占用了 RequestHandlerInterface::class，先取它会把
                // 请求绕过 MappedRequestHandler 直接交给 web handler，
                // POST /rpc 全部 404
                if ($container->has(MappedRequestHandler::class)) {
                    $handlerClass = MappedRequestHandler::class;
                } elseif ($container->has(RequestHandlerInterface::class)) {
                    // 优先取容器注册的 RequestHandlerInterface（WebConfiguration 的
                    // requestHandler bean 在构造时执行 AttributeProcessor 路由注册），
                    // 按 applicationClass(Slim\App) 直接取会跳过路由注册导致 404
                    $handlerClass = RequestHandlerInterface::class;
                } else {
                    $handlerClass = $applicationClass;
                }
                $handler = $container->get($handlerClass);
                if (!$handler instanceof RequestHandlerInterface) {
                    throw new \UnexpectedValueException(sprintf('Container entry %s is not a %s', $handlerClass, RequestHandlerInterface::class));
                }
            } catch (\Throwable $e) {
                // 默认直接抛出（与上面「不能回退到 fork 前的主进程容器」的原则一致）。
                // SWOOLE_ALLOW_FORK_FALLBACK=true 是显式、不推荐的逃生舱：允许复用
                // fork 副本让服务至少能跑，但可能复用主进程已建立的 DB/Redis 连接，
                // 存在连接状态不一致的风险，只应在排障时临时开启。
                if (!env_bool('SWOOLE_ALLOW_FORK_FALLBACK', false)) {
                    throw $e;
                }
                error_log('swoole worker fallback to forked handler: '.describe_error($e));

                return [$application, $this->createServerRequestCreator($this->getContainer()), $this->createEventDispatcher(), $this->getContainer()];
            }

            // 事件分发器必须来自同一个容器：容器里的 Telemetry 是单例，
            // 另一个容器的分发器会 flush 到空的 Provider 上
            return [$handler, $this->createServerRequestCreator($container), $this->createEventDispatcherFrom($container), $container];
        };
    }

    /**
     * 从主进程容器探测服务器扩展点（如 task worker，见 SwooleServerExtension）.
     *
     * 入口闭包在 getRunner 之前已执行，主进程容器必然已构建，本方法只是
     * 复用已构建的容器做一次 has() 探测；探测失败不影响现状行为
     * （不装扩展点组件时 runner 与改造前完全一致）.
     */
    private function findSwooleServerExtension(): ?SwooleServerExtension
    {
        try {
            $container = $this->getContainer();
            if ($container->has(SwooleServerExtension::class)) {
                $extension = $container->get(SwooleServerExtension::class);

                return $extension instanceof SwooleServerExtension ? $extension : null;
            }
        } catch (\Throwable $e) {
            error_log('[kuiper\runtime] probe SwooleServerExtension failed: '.describe_error($e));
        }

        return null;
    }

    /**
     * 从容器里取请求生命周期事件分发器（没有事件模块时返回 null）.
     */
    private function createEventDispatcher(): ?PsrEventDispatcher
    {
        try {
            return $this->createEventDispatcherFrom($this->getContainer());
        } catch (\Throwable) {
            // 事件分发器不可用时不影响应用运行
            return null;
        }
    }

    /**
     * 从指定容器里取请求生命周期事件分发器.
     */
    private function createEventDispatcherFrom(ContainerInterface $container): ?PsrEventDispatcher
    {
        if (!$container->has(PsrEventDispatcher::class)) {
            return null;
        }
        $dispatcher = $container->get(PsrEventDispatcher::class);

        return $dispatcher instanceof PsrEventDispatcher ? $dispatcher : null;
    }

    /**
     * 重新构建一个独立的容器（不缓存），用于 fork 后的 worker 进程。
     */
    public function buildContainer(): ContainerInterface
    {
        return $this->createContainer();
    }

    private function createServerRequestCreator(?ContainerInterface $container = null): ServerRequestCreator
    {
        $container ??= $this->getContainer();

        $serverRequestFactory = $container->get(ServerRequestFactoryInterface::class);
        $uriFactory = $container->get(UriFactoryInterface::class);
        $uploadedFileFactory = $container->get(UploadedFileFactoryInterface::class);
        $streamFactory = $container->get(StreamFactoryInterface::class);
        if (!$serverRequestFactory instanceof ServerRequestFactoryInterface
            || !$uriFactory instanceof UriFactoryInterface
            || !$uploadedFileFactory instanceof UploadedFileFactoryInterface
            || !$streamFactory instanceof StreamFactoryInterface) {
            throw new \RuntimeException('PSR-17 factories are not available');
        }

        return new ServerRequestCreator(
            $serverRequestFactory,
            $uriFactory,
            $uploadedFileFactory,
            $streamFactory
        );
    }

    protected function getArgument(\ReflectionParameter $parameter, ?string $type): mixed
    {
        return match ($type) {
            ContainerInterface::class => $this->getContainer(),
            default => parent::getArgument($parameter, $type),
        };
    }

    protected static function register(GenericRuntime $runtime): GenericRuntime
    {
        $runtime = parent::register($runtime);
        $runtime->options['runtimes'][ContainerInterface::class] = $runtime;

        return $runtime;
    }

    private function getBasePath(): string
    {
        // SymfonyRuntime/GenericRuntime 都不为 project_dir 提供默认值；
        // 直接取值会得到 Undefined array key 警告 + TypeError，与真正原因
        // （缺少 runtime 选项）毫无关联，故显式校验并给出可读错误
        $dir = $this->options['project_dir'] ?? null;
        if (!is_string($dir) || '' === $dir) {
            throw new \RuntimeException('Runtime option "project_dir" is required (e.g. $_SERVER["APP_RUNTIME_OPTIONS"] = \'{"project_dir":"..."}\')');
        }

        return $dir;
    }

    private function createContainer(): ContainerInterface
    {
        $config = $this->loadConfig();
        $classLoader = require $this->getBasePath().'/vendor/autoload.php';
        $composerJson = ComposerJson::read($this->getBasePath().'/composer.json');
        $containerConfigFile = $composerJson->getString('extra.kuiper.config-file', $config->getString('application.container_config'));
        // composer.json 里的路径通常是相对项目根目录的，FrankenPHP worker 会改变工作目录
        $containerConfigFile = $this->resolvePath($containerConfigFile);

        // Pre-create a logger for component scan debugging
        $logger = $this->createComponentScanLogger($config, $classLoader);

        $builder = new ContainerBuilder($classLoader, $config);

        // Configure default component scan cache and logger based on environment variable
        $this->configureComponentScanCache($builder);
        // setComponentScanLogger() 本身接受 null，无需外层判断
        $builder->setComponentScanLogger($logger);

        if (file_exists($containerConfigFile)) {
            $containerConfig = require $containerConfigFile;
        } else {
            $containerConfig = [];
        }
        $containerConfig = is_array($containerConfig) ? $containerConfig : [];

        // 自动装配清单（Spring Boot autoconfigure 式）：聚合根 composer.json 与
        // vendor/composer/installed.json 中各包 extra.kuiper 声明的配置类与扫描命名空间。
        // 应用 container.php 显式列出的排在后面（可覆盖框架默认），并从自动清单中去除；
        // 配置类的实际生效仍由 #[ConditionalOnClass] 等运行时条件过滤。
        $autoConfiguration = (new AutoConfigurationLoader())->load($this->getBasePath());
        // 显式清单里的字符串类名参与去重；配置类实例保持应用传入的原样，最后注册
        $explicitStrings = [];
        $explicitInstances = [];
        $declaredConfigurations = $containerConfig['configuration'] ?? [];
        if (is_array($declaredConfigurations)) {
            foreach ($declaredConfigurations as $configurationBean) {
                if (is_string($configurationBean)) {
                    $explicitStrings[] = $configurationBean;
                } elseif (is_object($configurationBean)) {
                    $explicitInstances[] = $configurationBean;
                }
            }
        }
        $autoConfiguration['configuration'] = AutoConfigurationLoader::mergeExplicit(
            $autoConfiguration['configuration'],
            $explicitStrings
        );

        if (!empty($autoConfiguration['configuration'])) {
            foreach ($autoConfiguration['configuration'] as $configurationBean) {
                if (is_string($configurationBean)) {
                    $configurationBean = new $configurationBean();
                }
                $builder->addConfiguration($configurationBean);
            }
        }
        foreach ($explicitInstances as $configurationBean) {
            $builder->addConfiguration($configurationBean);
        }
        $componentScan = array_merge(
            $autoConfiguration['component_scan'],
            is_array($containerConfig['component_scan'] ?? null) ? $containerConfig['component_scan'] : []
        );
        $componentScan = array_values(array_filter($componentScan, 'is_string'));
        if (!empty($componentScan)) {
            $builder->componentScan($componentScan);
        }

        $container = $builder->build();
        $config->replacePlaceholder(static function (string $key) {
            return !str_starts_with($key, 'ENV.');
        });

        return $container;
    }

    /**
     * Create a logger for component scan debugging.
     *
     * This creates a temporary container with just LoggerConfiguration
     * to get a LoggerInterface instance for component scan logging.
     *
     * @param Config      $config      The application config
     * @param ClassLoader $classLoader The Composer class loader
     *
     * @return LoggerInterface|null The logger instance, or null if creation fails
     */
    private function createComponentScanLogger(Config $config, ClassLoader $classLoader): ?LoggerInterface
    {
        // 临时容器的 build() 会无条件覆盖 ComponentCollection 与 ContainerRegistry
        // 两个进程级全局状态（见 ContainerBuilder::build()），不恢复会让此前通过
        // ComponentCollection::register() 静态登记的组件被清空、全局容器被替换。
        // 先保存两个状态并在 finally 恢复。
        // 注：为拿一个 logger 构建完整容器成本较高；彻底修复需要 LoggerConfiguration
        // 提供不依赖容器的静态工厂（涉及 logger 包，建议单独立项）。
        $previousComponentCollection = ComponentCollection::getInstance();
        $previousContainer = ContainerRegistry::get();
        try {
            $loggerBuilder = new ContainerBuilder($classLoader, $this->createScanLoggerConfig($config));
            $loggerBuilder->addConfiguration(new LoggerConfiguration());
            $tempContainer = $loggerBuilder->build();
            $logger = $tempContainer->get(LoggerInterface::class);

            return $logger instanceof LoggerInterface ? $logger : null;
        } catch (\Throwable $e) {
            // 日志创建失败不应阻止启动，但必须留下痕迹便于排查
            error_log('Cannot create component scan logger: '.describe_error($e));

            return null;
        } finally {
            ComponentCollection::setInstance($previousComponentCollection);
            ContainerRegistry::set($previousContainer);
        }
    }

    /**
     * 临时容器用的 logger 配置副本：剥掉 'otel' handler.
     *
     * 'otel' handler 的实现类（kuiper\otel\log\OtelLogHandler）由 kuiper/otel
     * 的 OtelConfiguration 提供 Bean（依赖 LoggerProviderInterface），而临时容器
     * 只装 LoggerConfiguration，解析该 handler 会失败 → 临时容器构建失败 →
     * error_log 每次启动刷一条 stderr（TODO #52）。component-scan 日志是启动期
     * 调试输出，不需要镜像到 OTel logs，剥掉该 handler 让临时 logger 退化为
     * 文件/控制台输出即可；真实容器有完整的自动装配，用户配置的错误仍会在
     * 真实容器构建时如实报错。
     *
     * runtime 包不依赖 otel 包，这里只按配置形状过滤：'type' => 'otel' 条目
     * （root logger 显式声明）与 application.otel.logs.enabled（自动挂载开关，
     * 约定见 LoggerConfiguration 的 handler 装配）。
     *
     * 注意不能用 clone：Config 的嵌套节点是共享的子 Config 对象，clone 后
     * set 会穿透到原配置；toArray() + Config::create() 重建才真正隔离。
     */
    private function createScanLoggerConfig(Config $config): Config
    {
        $scanConfig = Config::create($config->toArray());

        // 自动挂载路径：application.otel.logs.enabled 打开时 logger 自动挂 otel handler
        $scanConfig->set('application.otel.logs.enabled', false);

        // 显式挂载路径：root logger 的 handlers 里声明 ['type' => 'otel']
        $handlers = $scanConfig->get('application.logging.loggers.root.handlers', []);
        if (is_array($handlers)) {
            $kept = [];
            foreach ($handlers as $handlerConfig) {
                if (is_array($handlerConfig) && 'otel' === ($handlerConfig['type'] ?? null)) {
                    continue;
                }
                $kept[] = $handlerConfig;
            }
            $scanConfig->set('application.logging.loggers.root.handlers', $kept);
        }

        return $scanConfig;
    }

    /**
     * Configure default component scan cache based on environment variables.
     *
     * Environment variables:
     * - COMPONENT_SCAN_CACHE_ENABLED: boolean literal to enable caching (default: true)
     * - COMPONENT_SCAN_CACHE_TYPE: "ephemeral" (memory) or "file" (default: "ephemeral")
     * - COMPONENT_SCAN_CACHE_DIR: Directory for file cache (default: sys_get_temp_dir()/kuiper-component-scan)
     *
     * @param ContainerBuilder<\DI\Container> $builder
     */
    private function configureComponentScanCache(ContainerBuilder $builder): void
    {
        // env_bool 对大小写不敏感并对非法值抛异常；此前 'true' === env(...) 使
        // COMPONENT_SCAN_CACHE_ENABLED=TRUE 静默关闭缓存
        $cacheEnabled = env_bool('COMPONENT_SCAN_CACHE_ENABLED', true);

        if (!$cacheEnabled) {
            // Explicitly disable caching by setting null
            $builder->setComponentScanCache(null);

            return;
        }

        // Determine cache type (default: ephemeral/memory)
        $cacheType = env('COMPONENT_SCAN_CACHE_TYPE', 'ephemeral');

        // 此前任何未知类型都静默落到内存缓存，用户以为配了文件缓存其实没有
        $cache = match ($cacheType) {
            'file' => $this->createFileCache(),
            'ephemeral' => $this->createEphemeralCache(),
            default => throw new \InvalidArgumentException(sprintf('Unknown COMPONENT_SCAN_CACHE_TYPE "%s", expected "file" or "ephemeral"', (string) $cacheType)),
        };

        $builder->setComponentScanCache($cache);
    }

    /**
     * Create ephemeral (in-memory) cache for component scanning.
     * Suitable for single-request scenarios.
     */
    private function createEphemeralCache(): CacheItemPoolInterface
    {
        $driver = new Ephemeral(['max_items' => 1000]);

        return new CacheItemPool($driver);
    }

    /**
     * Create file-based cache for component scanning.
     * Suitable for multi-request scenarios with cache persistence.
     */
    private function createFileCache(): CacheItemPoolInterface
    {
        $cacheDir = env('COMPONENT_SCAN_CACHE_DIR', sys_get_temp_dir().'/kuiper-component-scan');
        $driver = new FileDriver(['dir' => $cacheDir, 'ttl' => 3600]);

        return new CacheItemPool($driver);
    }

    private function loadConfig(): Config
    {
        $config = Config::create([
            'application' => [
                'env' => env('APP_ENV', 'dev'),
                'name' => env('APP_NAME', 'app'),
                'config_file' => env('APP_CONFIG_FILE', $this->getBasePath().'/src/config.php'),
                'container_config' => env('APP_CONTAINER_CONFIG', $this->getBasePath().'/src/container.php'),
                'base_path' => $this->getBasePath(),
                'logging' => [
                    'path' => env('LOGGING_PATH', $this->getBasePath().'/logs'),
                ],
            ],
            'ENV' => array_merge($_ENV, $_SERVER),
        ]);
        $configFile = $this->resolvePath($config->getString('application.config_file'));
        if (file_exists($configFile)) {
            $config->merge(require $configFile);
        }

        return $config;
    }

    /**
     * 相对路径按项目根目录解析（FrankenPHP worker 的工作目录不是项目根目录）.
     */
    private function resolvePath(string $path): string
    {
        if ('' === $path || str_starts_with($path, '/') || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return $this->getBasePath().'/'.$path;
    }
}
