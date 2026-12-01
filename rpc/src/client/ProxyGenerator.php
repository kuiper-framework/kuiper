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

namespace kuiper\rpc\client;

use kuiper\swoole\pool\GeneratedClass;
use Laminas\Code\Generator\ClassGenerator;
use Laminas\Code\Generator\MethodGenerator;
use Laminas\Code\Generator\ParameterGenerator;
use Laminas\Code\Generator\TypeGenerator;
use Laminas\Code\Generator\ValueGenerator;

class ProxyGenerator implements ProxyGeneratorInterface
{
    /**
     * @param class-string $interfaceName
     * @param array<mixed> $context
     */
    public function generate(string $interfaceName, array $context = []): GeneratedClass
    {
        $reflection = new \ReflectionClass($interfaceName);
        if (!$reflection->isInterface()) {
            throw new \InvalidArgumentException("{$interfaceName} must be an interface");
        }

        $proxyClassName = $this->generateProxyClassName($interfaceName);
        $generator = new ClassGenerator();
        $generator->setName($proxyClassName);
        $generator->setImplementedInterfaces([$interfaceName]);

        $generator->addPropertyFromGenerator(
            new \Laminas\Code\Generator\PropertyGenerator('rpcExecutorFactory', null, \Laminas\Code\Generator\PropertyGenerator::FLAG_PRIVATE)
        );
        $constructor = new MethodGenerator('__construct');
        $constructor->setParameter(new ParameterGenerator('rpcExecutorFactory', RpcExecutorFactoryInterface::class));
        $constructor->setBody('$this->rpcExecutorFactory = $rpcExecutorFactory;');
        $generator->addMethodFromGenerator($constructor);

        foreach ($reflection->getMethods() as $method) {
            if ($method->isConstructor() || $method->isDestructor()) {
                continue;
            }

            $methodGenerator = $this->generateMethod($method);
            $generator->addMethodFromGenerator($methodGenerator);
        }

        $code = "<?php\n\ndeclare(strict_types=1);\n\n"
            .$generator->generate();

        return new GeneratedClass($proxyClassName, $code);
    }

    private function generateMethod(\ReflectionMethod $method): MethodGenerator
    {
        $methodGenerator = new MethodGenerator($method->getName());

        foreach ($method->getParameters() as $param) {
            $paramGenerator = new ParameterGenerator(name: $param->getName());
            $paramType = $this->renderType($param->getType(), $param->getDeclaringClass());
            if (null !== $paramType) {
                $paramGenerator->setType($paramType);
            }
            $paramGenerator->setPassedByReference($param->isPassedByReference());
            if ($param->isVariadic()) {
                // variadic 标记必须保留，否则代理签名与接口不兼容（eval 时 Fatal）
                $paramGenerator->setVariadic(true);
            } elseif ($param->isDefaultValueAvailable()) {
                // 构造函数只在默认值非 null 时才设置；null 默认值（?string $x = null）必须显式设置
                $paramGenerator->setDefaultValue(new ValueGenerator($param->getDefaultValue()));
            }
            $methodGenerator->setParameter($paramGenerator);
        }

        $returnType = $method->getReturnType();
        $isVoid = $returnType instanceof \ReflectionNamedType && 'void' === $returnType->getName();

        $methodName = $method->getName();
        $outParamNames = [];
        foreach ($method->getParameters() as $param) {
            if ($param->isPassedByReference()) {
                $outParamNames[] = $param->getName();
            }
        }
        // out 参数不参与请求参数，由服务端回填
        $callArgs = $this->buildCallArguments($method);

        $call = "\$this->rpcExecutorFactory->createExecutor(\$this, '{$methodName}', [{$callArgs}])";

        if ([] !== $outParamNames) {
            // TARS 多输出参数：列表解构把 [返回值, ...out] 依次回填到引用参数
            $returnVariable = 'result';
            while (in_array($returnVariable, $outParamNames, true)) {
                $returnVariable .= '_';
            }
            $targets = array_merge([$returnVariable], $outParamNames);
            $body = '[$'.implode(', $', $targets).'] = '.$call.'->executeAll();';
            if ($isVoid) {
                $body .= "\n    unset(\$".$returnVariable.');';
            } else {
                $body .= "\n    return \$".$returnVariable.';';
            }
        } elseif ($isVoid) {
            $body = $call.'->execute();';
        } else {
            $body = '$result = '.$call."->execute();\n    return \$result;";
        }

        $methodGenerator->setBody($body);

        // 用 TypeGenerator 渲染完整返回类型（含联合/交叉类型），
        // 省略返回类型对接口实现是放宽，PHP 会判签名不兼容
        $returnTypeString = $this->renderType($returnType, $method->getDeclaringClass());
        if (null !== $returnTypeString) {
            $methodGenerator->setReturnType($returnTypeString);
        }

        return $methodGenerator;
    }

    /**
     * 把反射类型渲染成完整类型声明串（含 "?"、联合/交叉类型）；无类型时返回 null.
     *
     * 参数与返回类型都必须保留原始类型，否则代理签名与接口不兼容（eval 时 Fatal）。
     *
     * @param \ReflectionClass<object>|null $declaringClass
     */
    private function renderType(?\ReflectionType $type, ?\ReflectionClass $declaringClass): ?string
    {
        if (!$type instanceof \ReflectionNamedType
            && !$type instanceof \ReflectionUnionType
            && !$type instanceof \ReflectionIntersectionType) {
            return null;
        }

        return TypeGenerator::fromReflectionType($type, $declaringClass)?->generate();
    }

    private function buildCallArguments(\ReflectionMethod $method): string
    {
        $parts = [];
        foreach ($method->getParameters() as $param) {
            // out 参数（引用参数）由服务端回填，不出现在请求参数里
            if ($param->isPassedByReference()) {
                continue;
            }
            $parts[] = "'".$param->getName()."' => \$".$param->getName();
        }

        return implode(', ', $parts);
    }

    private function generateProxyClassName(string $interfaceName): string
    {
        $parts = explode('\\', $interfaceName);
        $shortName = end($parts);

        // 不同命名空间的同名接口（如 A\DemoService 与 B\DemoService）必须生成不同类名：
        // GeneratedClass::eval() 见 class_exists 会跳过，否则第二个接口拿到的是实现第一个接口的代理
        return '\\kuiper\\rpc\\client\\generated\\'.$shortName.ucfirst(substr(sha1($interfaceName), 0, 8)).'Proxy';
    }
}
