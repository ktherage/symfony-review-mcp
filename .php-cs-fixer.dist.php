<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__.'/bin')
    ->in(__DIR__.'/src')
    ->in(__DIR__.'/tests')
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'phpdoc_to_comment' => ['ignored_tags' => ['var']],
        'declare_strict_types' => true,
    ])
    ->setFinder($finder)
;
