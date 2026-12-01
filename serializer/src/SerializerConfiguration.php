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

namespace kuiper\serializer;

use CuyZ\Valinor\Cache\FileSystemCache;
use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\NormalizerBuilder;
use DI\Attribute\Inject;

use function DI\factory;
use function DI\get;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\Configuration;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\reflection\ReflectionConfiguration;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\serializer\adapter\valinor\DateTimeTransformer;
use kuiper\serializer\adapter\ValinorSerializerAdapter;
use kuiper\serializer\compiler\CompiledTypeValidator;
use kuiper\serializer\compiler\TypeValidationCodeGenerator;
use kuiper\serializer\normalizer\BinaryStringNormalizer;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\normalizer\ExceptionNormalizer;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;

#[Configuration(dependsOn: [ReflectionConfiguration::class])]
class SerializerConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ContainerBuilderAwareTrait;
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'serializer' => [
                    'type' => env('SERIALIZER_TYPE', 'kuiper'),
                    'secret_key' => env('SERIALIZER_SECRET_KEY'),
                    'valinor' => [
                        'cache_enabled' => 'true' === env('VALINOR_CACHE_ENABLED', 'false'),
                        'cache_dir' => env('VALINOR_CACHE_DIR', 'cache/valinor'),
                    ],
                    // 反序列化安全配置
                    'security' => [
                        // 是否启用严格模式（只允许白名单中的类）
                        'strict_mode' => 'true' === env('SERIALIZER_STRICT_MODE', 'false'),
                        // 允许反序列化的类白名单（逗号分隔）
                        'allowed_classes' => env('SERIALIZER_ALLOWED_CLASSES', ''),
                    ],
                ],
            ],
        ]);

        return [
            NormalizerInterface::class => get(SerializerInterface::class),
            JsonSerializerInterface::class => get(SerializerInterface::class),
            // metadataCache 由 kuiper/cache 提供；未安装时退化为不缓存（可选依赖）
            ClassMetadataFactory::class => factory(static function (ContainerInterface $container): ClassMetadataFactory {
                $cache = $container->has('metadataCache') ? $container->get('metadataCache') : null;
                $docBlockFactory = $container->get(ReflectionDocBlockFactoryInterface::class);
                if (!$docBlockFactory instanceof ReflectionDocBlockFactoryInterface) {
                    throw new \RuntimeException('ReflectionDocBlockFactoryInterface is not available');
                }

                return new ClassMetadataFactory(
                    $docBlockFactory,
                    $cache instanceof CacheItemPoolInterface ? $cache : null
                );
            }),
        ];
    }

    /**
     * 获取序列化器签名密钥.
     *
     * 优先级:
     * 1. SERIALIZER_SECRET 环境变量 (推荐用于生产)
     * 2. APP_SECRET 或 APP_KEY 环境变量
     * 3. 开发环境使用默认密钥
     */
    private function getSecretKey(): string
    {
        // 从配置中获取
        $secret = $this->config->getString('application.serializer.secret_key');

        if (!empty($secret)) {
            return $secret;
        }

        // 回退到应用密钥
        $appSecret = env('APP_SECRET_KEY') ?: env('SECRET_KEY');
        if ($appSecret) {
            return hash('sha256', 'serializer:'.$appSecret);
        }

        // 开发环境使用默认密钥
        $env = env('APP_ENV') ?: 'dev';
        if ('prod' !== $env) {
            return hash('sha256', 'dev-secret-key-'.gethostname());
        }

        // 生产环境必须有密钥
        throw new \InvalidArgumentException("SERIALIZER_SECRET_KEY environment variable must be set in production environment.\n".'Generate one using: openssl rand -base64 32');
    }

    #[Bean]
    public function serializer(ContainerInterface $container, #[Inject('application.serializer.type')] ?string $type): SerializerInterface
    {
        $type ??= 'kuiper';

        $serializer = match ($type) {
            'valinor' => $this->createValinorSerializer($container),
            default => $container->get(Serializer::class),
        };
        if (!$serializer instanceof SerializerInterface) {
            throw new \InvalidArgumentException("Unknown serializer type '$type'");
        }

        return $serializer;
    }

    /**
     * Valinor 序列化器：cuyz/valinor 是可选依赖（suggest），
     * 未安装时给出可执行的安装提示，而不是容器解析失败。
     */
    private function createValinorSerializer(ContainerInterface $container): SerializerInterface
    {
        if (!class_exists(MapperBuilder::class)) {
            throw new \InvalidArgumentException('SERIALIZER_TYPE=valinor 需要 cuyz/valinor，请执行：composer require cuyz/valinor');
        }
        $adapter = $container->get(ValinorSerializerAdapter::class);
        if (!$adapter instanceof SerializerInterface) {
            throw new \InvalidArgumentException('Valinor serializer adapter is not a SerializerInterface');
        }

        return $adapter;
    }

    /**
     * @param array<mixed> $config
     */
    #[Bean]
    #[ConditionalOnClass(MapperBuilder::class)]
    public function valinorMapperBuilder(#[Inject('application.serializer.valinor')] ?array $config): MapperBuilder
    {
        $mapperBuilder = (new MapperBuilder())
            ->allowPermissiveTypes();

        // 配置缓存
        if ($config && !empty($config['cache_enabled'])) {
            $cacheDir = $config['cache_dir'] ?? 'cache/valinor';
            $mapperBuilder = $mapperBuilder->withCache(new FileSystemCache(is_string($cacheDir) ? $cacheDir : 'cache/valinor'));
        }

        return $mapperBuilder;
    }

    #[Bean]
    #[ConditionalOnClass(NormalizerBuilder::class)]
    public function valinorNormalizerBuilder(): NormalizerBuilder
    {
        $normalizerBuilder = new NormalizerBuilder();

        // 必须传实例：类字符串不是 callable，Valinor 会把它登记为属性型 transformer，全局转换失效
        // DateTimeTransformer 无副作用，满足 Valinor 对 pure-callable 的要求
        /** @var DateTimeTransformer&pure-callable $transformer */
        $transformer = new DateTimeTransformer();

        return $normalizerBuilder->registerTransformer($transformer);
    }

    /**
     * @param array<mixed> $securityConfig
     * @param array<mixed> $normalizers
     */
    #[Bean]
    public function kuiperSerializer(
        ClassMetadataFactory $classMetadataFactory,
        #[Inject('serializer.normalizers')]
        array $normalizers,
        #[Inject('application.serializer.security')]
        ?array $securityConfig,
    ): Serializer {
        // 解析安全配置
        $allowedClasses = [];
        $typeValidator = new CompiledTypeValidator(new TypeValidationCodeGenerator(), $this->getSecretKey());

        if ($securityConfig) {
            $strictMode = $securityConfig['strict_mode'] ?? false;

            // 解析白名单
            $allowedClassesStr = $securityConfig['allowed_classes'] ?? '';
            if (is_string($allowedClassesStr) && '' !== $allowedClassesStr) {
                $allowedClasses = array_map('trim', explode(',', $allowedClassesStr));
                $allowedClasses = array_filter($allowedClasses, fn ($class) => !empty($class));
            }
            if ($strictMode && empty($allowedClasses)) {
                throw new \InvalidArgumentException('Strict mode is enabled but no allowed classes are configured. Please set SERIALIZER_ALLOWED_CLASSES environment variable with a comma-separated list of allowed classes.');
            }
        }

        return new Serializer(
            $classMetadataFactory,
            $normalizers,
            $typeValidator,
            $allowedClasses,
        );
    }

    /**
     * @return array<string, NormalizerInterface>
     */
    #[Bean('serializer.normalizers')]
    public function serializerNormalizers(ContainerInterface $container): array
    {
        $resolve = static function (ContainerInterface $container, string $id): NormalizerInterface {
            $normalizer = $container->get($id);
            if (!$normalizer instanceof NormalizerInterface) {
                throw new \InvalidArgumentException("$id is not a NormalizerInterface");
            }

            return $normalizer;
        };

        return [
            \DateTimeInterface::class => $resolve($container, DateTimeNormalizer::class),
            BinaryString::class => $resolve($container, BinaryStringNormalizer::class),
            \Exception::class => $resolve($container, ExceptionNormalizer::class),
            \UnitEnum::class => $resolve($container, PhpEnumNormalizer::class),
        ];
    }
}
