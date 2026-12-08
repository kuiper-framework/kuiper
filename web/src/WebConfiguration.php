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

namespace kuiper\web;

use DI\Attribute\Inject;

use function DI\autowire;
use function DI\factory;
use function DI\get;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\Configuration;
use kuiper\di\BeanAwareInjection;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilderAwareInterface;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;
use function kuiper\helper\env_bool;

use kuiper\logger\LoggerConfiguration;
use kuiper\logger\LoggerFactoryInterface;
use kuiper\serializer\SerializerInterface;
use kuiper\swoole\concurrency\ConcurrencyFactory;
use kuiper\web\exception\RedirectException;
use kuiper\web\exception\UnauthorizedException;
use kuiper\web\handler\DefaultLoginUrlBuilder;
use kuiper\web\handler\ErrorHandler;
use kuiper\web\handler\HttpRedirectHandler;
use kuiper\web\handler\IncludeStacktrace;
use kuiper\web\handler\LogErrorRenderer;
use kuiper\web\handler\LoginUrlBuilderInterface;
use kuiper\web\handler\UnauthorizedErrorHandler;
use kuiper\web\http\MediaType;
use kuiper\web\logging\LogFormatterInterface;
use kuiper\web\logging\TextFormatter;
use kuiper\web\middleware\AccessLog;
use kuiper\web\middleware\HealthyStatus;
use kuiper\web\middleware\RemoteAddress;
use kuiper\web\middleware\Session;
use kuiper\web\ratelimit\FixedWindowRateLimiter;
use kuiper\web\ratelimit\RateLimiterInterface;
use kuiper\web\ratelimit\RequestKeyResolver;
use kuiper\web\ratelimit\Storage\CacheRateLimitStorage;
use kuiper\web\security\Acl;
use kuiper\web\security\AclInterface;
use kuiper\web\security\SecurityContext;
use kuiper\web\security\UserIdentityNormalizer;
use kuiper\web\security\UserIdentityNormalizerInterface;
use kuiper\web\session\CacheSessionHandler;
use kuiper\web\session\CacheStoreSession;
use kuiper\web\session\CacheStoreSessionFactory;
use kuiper\web\session\SessionFactoryInterface;
use kuiper\web\view\LazyView;
use kuiper\web\view\PhpView;
use kuiper\web\view\TwigView;
use kuiper\web\view\ViewAwareInterface;
use kuiper\web\view\ViewInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Error\Renderers\HtmlErrorRenderer;
use Slim\Error\Renderers\JsonErrorRenderer;
use Slim\Error\Renderers\PlainTextErrorRenderer;
use Slim\Error\Renderers\XmlErrorRenderer;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Factory\AppFactory;
use Slim\Interfaces\ErrorHandlerInterface;
use Slim\Interfaces\ErrorRendererInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Middleware\BodyParsingMiddleware;
use Slim\Middleware\ErrorMiddleware;
use Twig\Environment as Twig;
use Twig\Loader\FilesystemLoader;

#[Configuration(dependsOn: [HttpMessageFactoryConfiguration::class])]
#[ConditionalOnClass(App::class)]
class WebConfiguration implements DefinitionConfiguration, ConfigAwareInterface, ContainerBuilderAwareInterface
{
    use ConfigAwareTrait;
    use ContainerBuilderAwareTrait;

    /**
     * 验证 Web 配置的有效性.
     *
     * @throws \InvalidArgumentException 如果配置无效
     */
    private function validateConfig(): void
    {
        /** @var array<string, mixed> $webConfig */
        $webConfig = $this->config->get('application.web');

        // 验证日志采样率
        if (isset($webConfig['log_sample_rate']) && is_numeric($webConfig['log_sample_rate'])) {
            $sampleRate = (float) $webConfig['log_sample_rate'];
            if ($sampleRate < 0.0 || $sampleRate > 1.0) {
                throw new \InvalidArgumentException(\sprintf('配置项 application.web.log_sample_rate 必须在 0.0 到 1.0 之间,当前值: %f', $sampleRate));
            }
        }

        // 验证请求体大小限制
        if (isset($webConfig['log_max_body_size']) && is_numeric($webConfig['log_max_body_size'])) {
            $maxBodySize = (int) $webConfig['log_max_body_size'];
            if ($maxBodySize < 0) {
                throw new \InvalidArgumentException(\sprintf('配置项 application.web.log_max_body_size 必须大于等于 0,当前值: %d', $maxBodySize));
            }
        }

        $sessionConfig = $webConfig['session'] ?? [];
        if (!is_array($sessionConfig)) {
            $sessionConfig = [];
        }
        /** @var array<string, mixed> $sessionConfig */

        // 验证会话生命周期
        if (isset($sessionConfig['cookie_lifetime']) && is_numeric($sessionConfig['cookie_lifetime'])) {
            $lifetime = (int) $sessionConfig['cookie_lifetime'];
            if ($lifetime < 0) {
                throw new \InvalidArgumentException(\sprintf('配置项 application.web.session.cookie_lifetime 必须大于等于 0,当前值: %d', $lifetime));
            }
        }

        // 验证会话安全密钥
        if (isset($sessionConfig['encryption_key'])) {
            $key = $sessionConfig['encryption_key'];
            if (!is_string($key) || 32 !== strlen($key)) {
                throw new \InvalidArgumentException('配置项 application.web.session.encryption_key 必须是正好 32 字节的字符串');
            }
        }

        if (isset($sessionConfig['signing_key'])) {
            $key = $sessionConfig['signing_key'];
            if (!is_string($key) || strlen($key) < 32) {
                throw new \InvalidArgumentException('配置项 application.web.session.signing_key 必须至少 32 字节的字符串');
            }
        }

        // 会话反序列化白名单（TODO #54）：类名数组或逗号分隔字符串
        if (isset($sessionConfig['allowed_classes'])) {
            $allowedClasses = $sessionConfig['allowed_classes'];
            if (!is_string($allowedClasses) && !is_array($allowedClasses)) {
                throw new \InvalidArgumentException('配置项 application.web.session.allowed_classes 必须是类名数组或逗号分隔的字符串');
            }
        }
    }

    public function getDefinitions(): array
    {
        // 实现了 ViewAwareInterface 的组件（控制器等）自动注入视图，
        // 这样 ControllerTrait::render() / $this->view 才能使用。
        // 注入的是 LazyView 占位（独立 bean，注入参数必须是 Reference 而非
        // factory helper）：真实视图延迟到首次 render 才解析，避免未配置模板
        // 目录的 API 形态应用在控制器创建期就因构造 Twig 环境抛 LoaderError
        if (null === $this->containerBuilder) {
            throw new \LogicException('ContainerBuilder is not injected');
        }
        $this->containerBuilder->addBeanAwareInjection(new BeanAwareInjection(
            ViewAwareInterface::class,
            'setView',
            static function (): array {
                return [get(LazyView::class)];
            }
        ));
        $this->config->mergeWhenAbsent([
            'application' => [
                'web' => [
                    'log_file' => env('WEB_LOG_FILE', '{application.logging.path}/access.log'),
                    'log_post_body' => env_bool('WEB_LOG_POST_BODY'),
                    'log_max_body_size' => (int) env('WEB_LOG_MAX_BODY_SIZE', '1024'), // 默认 1KB
                    'log_sample_rate' => (float) env('WEB_LOG_SAMPLE_RATE', '1.0'),
                    'namespace' => env('WEB_NAMESPACE'),
                    'context_url' => env('WEB_CONTEXT_URL', ''),
                    'health_check_enabled' => env_bool('WEB_HEALTH_CHECK_ENABLED'),
                    'access_log_enabled' => env_bool('WEB_ACCESS_LOG_ENABLED', true),
                    // RPC HTTP 请求（POST /rpc）计入访问日志：与 web 请求同文件同格式，
                    // 路径 /rpc 天然区分。仅在 access_log_enabled 为 true 时生效。
                    // JSON-RPC 业务错误在 HTTP 层仍是 200（协议标准），access.log 不
                    // 表达 RPC 成败，成败语义由 rpc 组件的 server\middleware\AccessLog
                    // （默认启用，写独立的 rpc-access.log）提供；RpcServerConfiguration 读取本键装配
                    'access_log_include_rpc' => env_bool('WEB_ACCESS_LOG_INCLUDE_RPC', true),
                    'error' => [
                        'display' => env_bool('WEB_ERROR_DISPLAY'),
                        'logging' => env_bool('WEB_ERROR_LOGGING', true),
                        'include_stacktrace' => env('WEB_ERROR_INCLUDE_STACKTRACE', 'on_trace_param'),
                        'handlers' => [
                            RedirectException::class => HttpRedirectHandler::class,
                            UnauthorizedException::class => UnauthorizedErrorHandler::class,
                            HttpUnauthorizedException::class => UnauthorizedErrorHandler::class,
                        ],
                    ],
                    'view' => [
                        'engine' => env('WEB_VIEW_ENGINE'),
                        'path' => env('WEB_VIEW_PATH', '{application.base_path}/resources/views'),
                    ],
                    // 未认证请求的处理方式（TODO #51）：
                    // redirect=false（默认）返回 401，适配 API 形态服务；
                    // redirect=true 时 302 跳转 login.url（浏览器表单场景），
                    // 跳转地址附带 redirect_param 查询参数记录来源页面
                    'login' => [
                        'redirect' => env_bool('WEB_LOGIN_REDIRECT'),
                        'url' => env('WEB_LOGIN_URL', '/login'),
                        'redirect_param' => env('WEB_LOGIN_REDIRECT_PARAM', 'redirect'),
                    ],
                    'session' => [
                        'enabled' => env_bool('WEB_SESSION_ENABLED'),
                        'prefix' => env('WEB_SESSION_PREFIX'),
                        'cookie_name' => env('WEB_SESSION_COOKIE_NAME'),
                        'cookie_lifetime' => (int) env('WEB_SESSION_COOKIE_LIFETIME', '1800'),
                        // 会话 Cookie 安全属性：显式配置，不依赖 PHP 原生 session ini
                        'cookie_httponly' => env_bool('WEB_SESSION_COOKIE_HTTPONLY', true),
                        // null 表示按请求是否 https 自动决定
                        'cookie_secure' => null === env('WEB_SESSION_COOKIE_SECURE')
                            ? null
                            : env_bool('WEB_SESSION_COOKIE_SECURE'),
                        'cookie_samesite' => env('WEB_SESSION_COOKIE_SAMESITE', 'Lax'),
                        'cookie_path' => env('WEB_SESSION_COOKIE_PATH', '/'),
                        'cookie_domain' => env('WEB_SESSION_COOKIE_DOMAIN'),
                        // 会话数据反序列化白名单（TODO #54）：仅显式列出的类允许还原，
                        // 空/未配置等价于 false（禁止一切对象实例化，默认加固）。
                        // 旧格式直存业务身份对象时，把该类加入白名单，否则对象会变成
                        // __PHP_Incomplete_Class 被丢弃（用户被判未登录）。
                        'allowed_classes' => env('WEB_SESSION_ALLOWED_CLASSES'),
                    ],
                    'rate_limit' => [
                        'enabled' => env_bool('WEB_RATE_LIMIT_ENABLED'),
                        'request_key' => env('WEB_RATE_LIMIT_REQUEST_KEY', 'ip'),
                        'window' => (int) env('WEB_RATE_LIMIT_WINDOW', '60'),
                        'limit' => (int) env('WEB_RATE_LIMIT_LIMIT', '100'),
                    ],
                    // 可信反向代理列表：IP 或 CIDR 网段，逗号分隔。
                    // 反向代理部署必须配置，否则所有请求共享 REMOTE_ADDR 一个限流桶
                    'trusted_proxies' => self::splitTrustedProxies(env('WEB_TRUSTED_PROXIES', '')),
                    // 可信代理跳数（含 REMOTE_ADDR 本身）：默认 1 表示只信任直连代理，
                    // 客户端 IP 取 X-Forwarded-For 最右一条（直连代理追加的对端地址）；
                    // 链路上多一层可信代理时设为 2。可信网段较宽时（如 10.0.0.0/8）
                    // 必须保持默认，否则真实客户端地址会被当作代理剥离，采信伪造值
                    'trusted_proxy_hops' => (int) env('WEB_TRUSTED_PROXY_HOPS', (string) RemoteAddress::DEFAULT_TRUSTED_PROXY_HOPS),
                ],
                'logging' => [
                    'loggers' => [
                        'AccessLogLogger' => LoggerConfiguration::createAccessLogger('{application.web.log_file}'),
                    ],
                    'logger' => [
                        AccessLog::class => 'AccessLogLogger',
                    ],
                ],
            ],
        ]);
        $this->validateConfig();
        $this->addMiddleware();

        // 可信反向代理：RemoteAddress 的静态配置在装配期统一绑定，
        // 用户配置优先于 WEB_TRUSTED_PROXIES 环境变量
        $trustedProxies = $this->config->get('application.web.trusted_proxies', []);
        if (is_string($trustedProxies)) {
            $trustedProxies = self::splitTrustedProxies($trustedProxies);
        }
        RemoteAddress::setTrustedProxies(is_array($trustedProxies) ? array_values($trustedProxies) : []);

        $trustedProxyHops = $this->config->get('application.web.trusted_proxy_hops', RemoteAddress::DEFAULT_TRUSTED_PROXY_HOPS);
        RemoteAddress::setTrustedProxyHops(
            is_numeric($trustedProxyHops) ? max(1, (int) $trustedProxyHops) : RemoteAddress::DEFAULT_TRUSTED_PROXY_HOPS
        );

        // 启动告警：可信网段覆盖大段私网（/8、/16）时，真实客户端地址也会
        // 命中可信列表，限流键可被伪造。经 error_log 输出（装配期还没有
        // 可用的 logger，trigger_error 在无 set_error_handler 时会被静默吞掉）
        foreach (RemoteAddress::getBroadTrustedProxies() as $broadProxy) {
            error_log(\sprintf(
                '[kuiper\web] 可信代理网段 %s 覆盖大段私网，真实客户端地址也会命中可信列表，'
                .'IP 限流键可被 X-Forwarded-For 伪造；请收窄网段，并保持 trusted_proxy_hops 为 1（或按实际代理层数设置）',
                $broadProxy
            ));
        }

        // 安全组件实现可通过 application.web.security.components 在装配期声明替换
        $securityComponents = $this->config->get('application.web.security.components', []);
        if (is_array($securityComponents)) {
            SecurityContext::setComponents($securityComponents);
        }

        $definitions = [
            ErrorRendererInterface::class => autowire(LogErrorRenderer::class),
            RouteCollectorProxyInterface::class => \DI\get(App::class),
            AclInterface::class => autowire(Acl::class),
            AttributeProcessorInterface::class => autowire(AttributeProcessor::class)
                ->constructorParameter('contextUrl', get('application.web.context_url'))
                ->constructorParameter('namespace', get('application.web.namespace')),
            // 未认证请求默认 401；application.web.login.redirect=true 时才 302 跳登录页
            UnauthorizedErrorHandler::class => autowire(UnauthorizedErrorHandler::class)
                ->constructorParameter('redirectToLogin', get('application.web.login.redirect')),
            // 控制器视图注入的延迟占位：真实视图首次 render 才解析
            LazyView::class => factory(static function (ContainerInterface $container): LazyView {
                return new LazyView(static function () use ($container): ViewInterface {
                    $view = $container->get(ViewInterface::class);
                    \assert($view instanceof ViewInterface);

                    return $view;
                });
            }),
        ];
        if (class_exists(Twig::class) && 'twig' === $this->config->getString('application.web.view.engine', 'twig')) {
            $definitions[ViewInterface::class] = factory([$this, 'twigView'])
                ->parameter('options', get('application.web.view'));
        } else {
            $definitions[ViewInterface::class] = factory([$this, 'phpView'])
                ->parameter('options', get('application.web.view'));
        }

        return $definitions;
    }

    /**
     * @return App<ContainerInterface>
     */
    #[Bean]
    public function slimApp(ContainerInterface $container): App
    {
        $app = AppFactory::createFromContainer($container);
        $app->getRouteCollector()->setDefaultInvocationStrategy(new ControllerInvocationStrategy());

        return $app;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    #[Bean]
    public function requestHandler(ContainerInterface $container, App $app, AttributeProcessorInterface $annotationProcessor): RequestHandlerInterface
    {
        $annotationProcessor->process();
        $middlewares = $container->get('application.web.middleware');
        if (is_array($middlewares)) {
            // 数组前面的先运行
            ksort($middlewares);
            $middlewares = array_reverse($middlewares);
            foreach ($middlewares as $middleware) {
                $resolved = is_string($middleware) ? $container->get($middleware) : $middleware;
                if ($resolved instanceof MiddlewareInterface || is_callable($resolved)) {
                    $app->add($resolved);
                }
            }
        }

        return $app;
    }

    #[Bean]
    public function accessLog(
        LogFormatterInterface $logFormatter,
        LoggerFactoryInterface $loggerFactory,
        #[Inject('application.web.log_sample_rate')]
        float $sampleRate,
    ): AccessLog {
        $log = new AccessLog($logFormatter, null, $sampleRate);
        $log->setLogger($loggerFactory->create(AccessLog::class));

        return $log;
    }

    #[Bean]
    public function rateLimiter(CacheItemPoolInterface $cache): RateLimiterInterface
    {
        $storage = new CacheRateLimitStorage($cache, ConcurrencyFactory::createLock());
        // 默认值由配置层统一提供，这里经 Config 类型化 getter 取值并强转
        // （注入的数组可能被外部配置覆盖为字符串）

        return new FixedWindowRateLimiter(
            $storage,
            new RequestKeyResolver($this->config->getString('application.web.rate_limit.request_key', 'ip'), true),
            $this->config->getInt('application.web.rate_limit.window', 60),
            $this->config->getInt('application.web.rate_limit.limit', 100)
        );
    }

    /**
     * @param array<mixed> $config
     */
    #[Bean]
    public function accessLogTextFormatter(#[Inject('application.web')] array $config): LogFormatterInterface
    {
        $extraFields = ['query'];
        // 只有在启用日志记录 POST 请求体时才添加 body 字段
        if (!empty($config['log_post_body'])) {
            $extraFields[] = 'body';
        }

        $maxBodySize = $config['log_max_body_size'] ?? 1024; // 默认最大 1KB

        return new TextFormatter(
            extra: $extraFields,
            maxBodySize: is_numeric($maxBodySize) ? (int) $maxBodySize : 1024
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, mixed>    $options
     */
    #[Bean]
    public function errorMiddleware(
        ContainerInterface $container,
        App $app,
        LoggerFactoryInterface $loggerFactory,
        ErrorHandlerInterface $defaultErrorHandler,
        #[Inject('application.web.error')]
        ?array $options,
    ): ErrorMiddleware {
        $errorMiddleware = new ErrorMiddleware(
            $app->getCallableResolver(),
            $app->getResponseFactory(),
            (bool) ($options['display'] ?? $options['display_error'] ?? false),
            (bool) ($options['logging'] ?? $options['log_error'] ?? true),
            false,
            $loggerFactory->create(ErrorMiddleware::class)
        );
        $errorHandlers = $options['handlers'] ?? [];
        if (is_array($errorHandlers)) {
            foreach ($errorHandlers as $type => $errorHandler) {
                if (is_string($type) && is_string($errorHandler)) {
                    $resolved = $container->get($errorHandler);
                    if (is_callable($resolved) || is_string($resolved)) {
                        $errorMiddleware->setErrorHandler($type, $resolved);
                    }
                }
            }
        }
        foreach (ComponentCollection::getComponents(attribute\ErrorHandler::class) as $component) {
            $errorHandler = $container->get($component->getComponentClass()->getName());
            /** @var attribute\ErrorHandler $handlerAttribute */
            $handlerAttribute = $component->getComponentAttribute();
            foreach ($handlerAttribute->getExceptions() as $type) {
                if (is_callable($errorHandler) || is_string($errorHandler)) {
                    $errorMiddleware->setErrorHandler($type, $errorHandler);
                }
            }
        }
        $errorMiddleware->setDefaultErrorHandler($defaultErrorHandler);

        return $errorMiddleware;
    }

    /**
     * @return array<mixed>
     */
    #[Bean('webErrorRenderers')]
    public function webErrorRenderers(ContainerInterface $container): array
    {
        return [
            MediaType::APPLICATION_JSON => $container->get(JsonErrorRenderer::class),
            MediaType::APPLICATION_XML => $container->get(XmlErrorRenderer::class),
            MediaType::TEXT_XML => $container->get(XmlErrorRenderer::class),
            MediaType::TEXT_HTML => $container->get(HtmlErrorRenderer::class),
            MediaType::TEXT_PLAIN => $container->get(PlainTextErrorRenderer::class),
        ];
    }

    /**
     * @param array<mixed> $errorRenderers
     */
    #[Bean]
    public function defaultErrorHandler(
        ResponseFactoryInterface $responseFactory,
        LoggerFactoryInterface $loggerFactory,
        ErrorRendererInterface $logErrorRenderer,
        #[Inject('webErrorRenderers')]
        array $errorRenderers,
        #[Inject('application.web.error.include_stacktrace')]
        ?string $includeStacktrace,
    ): ErrorHandlerInterface {
        $logger = $loggerFactory->create(ErrorHandler::class);

        // 根据配置和环境确定堆栈跟踪策略
        $strategy = $this->determineIncludeStacktraceStrategy($includeStacktrace, $logger);

        $renderers = [];
        foreach ($errorRenderers as $contentType => $renderer) {
            if (is_string($contentType) && $renderer instanceof ErrorRendererInterface) {
                $renderers[$contentType] = $renderer;
            }
        }

        return new ErrorHandler(
            $responseFactory,
            $renderers,
            $logErrorRenderer,
            $logger,
            includeStacktraceStrategy: $strategy
        );
    }

    /**
     * 根据配置和环境确定堆栈跟踪显示策略.
     *
     * 安全注意事项:
     * - 生产环境强制使用 NEVER 策略，其他值会产生警告
     * - 开发环境允许使用任意策略
     *
     * @param string|null $configuredStrategy 配置的策略值
     *
     * @return string 最终的策略值
     */
    private function determineIncludeStacktraceStrategy(?string $configuredStrategy, LoggerInterface $logger): string
    {
        // 生产环境强制 NEVER：堆栈可能包含文件路径、SQL、密钥等敏感信息，
        // 配置为非 never 时仅告警，但最终策略仍强制为 NEVER
        if (!$this->isDevelopmentEnvironment()) {
            if (null !== $configuredStrategy && IncludeStacktrace::NEVER !== $configuredStrategy) {
                // 经 logger 告警：@trigger_error 在无 set_error_handler 时会被静默吞掉
                $logger->warning(\sprintf(
                    '生产环境不允许启用堆栈跟踪显示 (当前值: %s)，已强制为 "never"。',
                    $configuredStrategy
                ));
            }

            return IncludeStacktrace::NEVER;
        }

        // 开发环境允许任意策略；未配置时默认在带 trace 参数时显示堆栈
        return $configuredStrategy ?? IncludeStacktrace::ON_TRACE_PARAM;
    }

    /**
     * 检查是否为开发环境.
     *
     * @return bool 如果为开发环境返回 true
     */
    private function isDevelopmentEnvironment(): bool
    {
        // 检查常见的开发环境标识（统一走 env() 入口，便于测试覆盖）
        $envName = strtolower((string) env('APP_ENV', 'production'));

        return in_array($envName, ['dev', 'development', 'local'], true)
            || env_bool('APP_DEBUG', false);
    }

    #[Bean]
    public function responseFactory(): ResponseFactoryInterface
    {
        return AppFactory::determineResponseFactory();
    }

    /**
     * @param array<mixed> $options
     */
    public function phpView(?array $options): ViewInterface
    {
        $basePath = $this->config->get('application.base_path');
        $rawPath = $options['path'] ?? $basePath ?? getcwd();
        $viewPath = rtrim(is_string($rawPath) ? $rawPath : (string) getcwd(), '/');

        $extension = $options['extension'] ?? '.php';

        return new PhpView($viewPath, is_string($extension) ? $extension : '.php');
    }

    /**
     * @param array<mixed> $options
     */
    public function twigView(?array $options): ViewInterface
    {
        $basePath = $this->config->get('application.base_path');
        $loaderPath = $options['path'] ?? $basePath ?? getcwd();
        if (is_array($loaderPath)) {
            $loaderPath = array_values(array_filter($loaderPath, 'is_string'));
        } elseif (!is_string($loaderPath)) {
            $loaderPath = (string) getcwd();
        }

        $loader = new FilesystemLoader($loaderPath);

        $aliases = $options['alias'] ?? null;
        if (is_array($aliases)) {
            foreach ($aliases as $alias => $path) {
                if (is_string($path)) {
                    $loader->addPath($path, (string) $alias);
                }
            }
        }

        $twig = new Twig($loader, $options ?? []);
        $globals = $options['globals'] ?? null;
        if (is_array($globals)) {
            foreach ($globals as $name => $value) {
                $twig->addGlobal((string) $name, $value);
            }
        }

        $extension = $options['extension'] ?? null;

        return new TwigView($twig, is_string($extension) ? $extension : null);
    }

    /**
     * @param array<mixed> $sessionConfig
     */
    #[Bean]
    public function sessionFactory(
        CacheItemPoolInterface $cache,
        ContainerInterface $container,
        #[Inject('application.web.session')]
        ?array $sessionConfig,
    ): SessionFactoryInterface {
        // 缺省填充：+ 号左侧优先，只需补 auto_start 与 CacheSessionHandler 读取的 lifetime 键
        $sessionConfig = ($sessionConfig ?? []) + [
            'auto_start' => true,
            'lifetime' => $sessionConfig['cookie_lifetime'] ?? null,
        ];

        // 会话数据校验失败时经项目 logger 告警（logger 配置未加载时降级为静默丢弃）
        $loggerFactory = $container->has(LoggerFactoryInterface::class)
            ? $container->get(LoggerFactoryInterface::class)
            : null;
        $logger = $loggerFactory instanceof LoggerFactoryInterface
            ? $loggerFactory->create(CacheStoreSession::class)
            : null;

        return new CacheStoreSessionFactory(new CacheSessionHandler($cache, $sessionConfig), $sessionConfig, $logger);
    }

    #[Bean]
    public function loginUrlBuilder(
        #[Inject('application.web.login.url')]
        ?string $loginUrl,
        #[Inject('application.web.login.redirect_param')]
        ?string $redirectParam,
    ): LoginUrlBuilderInterface {
        return new DefaultLoginUrlBuilder($loginUrl ?? '/login', $redirectParam ?? 'redirect');
    }

    /**
     * 把逗号分隔的可信代理配置拆成列表.
     *
     * @return list<string>
     */
    private static function splitTrustedProxies(?string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value ?? '')),
            static fn (string $proxy): bool => '' !== $proxy
        ));
    }

    private function addMiddleware(): void
    {
        $configuredMiddlewares = $this->config->get('application.web.middleware', []);
        $middlewares = is_array($configuredMiddlewares) ? $configuredMiddlewares : [];
        if ($this->config->getBool('application.web.health_check_enabled')
            && !in_array(HealthyStatus::class, $middlewares, true)) {
            $middlewares[] = HealthyStatus::class;
        }
        if (!in_array(ErrorMiddleware::class, $middlewares, true)) {
            $middlewares[] = ErrorMiddleware::class;
        }
        if (!in_array(AccessLog::class, $middlewares, true)
            && $this->config->getBool('application.web.access_log_enabled')) {
            if (in_array(HealthyStatus::class, $middlewares, true)) {
                $pos = array_search(HealthyStatus::class, $middlewares, true);
                if (is_int($pos)) {
                    array_splice($middlewares, $pos + 1, 0, AccessLog::class);
                }
            } else {
                $pos = array_search(ErrorMiddleware::class, $middlewares, true);
                if (is_int($pos)) {
                    array_splice($middlewares, $pos, 0, AccessLog::class);
                }
            }
        }
        if (!in_array(BodyParsingMiddleware::class, $middlewares, true)) {
            $middlewares[] = BodyParsingMiddleware::class;
        }
        if ($this->config->getBool('application.web.session.enabled')
            && !in_array(Session::class, $middlewares, true)) {
            $middlewares[] = Session::class;
        }
        $this->config->set('application.web.middleware', $middlewares);
    }

    #[Bean]
    public function userIdentityNormalizer(SerializerInterface $serializer): UserIdentityNormalizerInterface
    {
        return new UserIdentityNormalizer($serializer);
    }
}
