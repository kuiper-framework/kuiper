<?php

declare(strict_types=1);

$config = new PhpCsFixer\Config();

$finder = PhpCsFixer\Finder::create()
    // monorepo：各包的 src 与根 tests；v0.8 遗留包暂不纳入
    ->in([
        'cache/src', 'console/src', 'db/src', 'di/src', 'event/src', 'helper/src',
        'http-client/src', 'logger/src', 'otel/src', 'reflection/src', 'resilience/src',
        'rpc/src', 'runtime/src', 'serializer/src', 'swoole/src', 'task/src', 'web/src',
        'tests',
    ])
    ->notPath(['config.php', 'fixtures']);

return $config
    ->setFinder($finder)
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'strict_param' => true,
        'declare_strict_types' => true,
        'array_syntax' => ['syntax' => 'short'],
        'method_argument_space' => [
            'on_multiline' => 'ensure_fully_multiline'
        ],
        'ordered_imports' => true,
        'no_superfluous_phpdoc_tags' => false,
        'no_unused_imports' => true,
        'phpdoc_to_comment' => false,
        'no_alias_functions' => false
    ]);
