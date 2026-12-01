<?php

declare(strict_types=1);

namespace Psalm\Internal\Stubs;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Namespace_;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;

/**
 * @param array<array-key, array|string>|string $callMap
 * @return array<array-key, array|string>|string
 */
function internalNormalizeCallMap(array|string $callMap, string|int $key = 0): array|string
{
    if (is_string($callMap)) {
        if ($key === -2) {
            return $callMap;
        }
        return Type::parseString($callMap === '' ? 'mixed' : $callMap)->getId(true);
    }

    $new = [];

    $value = null;
    foreach ($callMap as $key => $value) {
        /** @var array<array-key, array|string>|string $value */
        $value = $value;
        $new[is_string($key) && is_array($value) ? strtolower($key) : $key] = internalNormalizeCallMap($value, $key);
    }
    if (is_array($value) && $key !== 'old' && $key !== 'new') {
        ksort($new);
    }

    return $new;
}

/**
 * @param array<array-key, array|string>|string $callMap
 * @return array<array-key, array|string>|string
 */
function normalizeCallMap(array|string $callMap): array|string
{
    return internalNormalizeCallMap($callMap);
}

/**
 * @param array<string|int, string> $parameters
 * @return array<string, array{byRef: bool, name?: string, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string}>
 * @psalm-pure
 */
function normalizeParameters(string $func, array $parameters): array
{

    /**
     * Parse the parameter names from the map.
     *
     * @var array<string, array{byRef: bool, name?: string, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string}>
     */
    $normalizedEntries = [];
    
    foreach ($parameters as $key => $entry) {
        if (is_int($key)) {
            continue;
        }
        $normalizedKey = $key;
        /**
         * @var array{byRef: bool, name?: string, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string} $normalizedEntry
         */
        $normalizedEntry = [
            'variadic' => false,
            'byRef' => false,
            'optional' => false,
            'type' => $entry,
        ];

        do {
            if (strncmp($normalizedKey, '...', 3) === 0) {
                $normalizedEntry['variadic'] = true;
                $normalizedKey = substr($normalizedKey, 3);
                continue;
            }

            if (strncmp($normalizedKey, '&', 1) === 0) {
                $normalizedEntry['byRef'] = true;
                $normalizedKey = substr($normalizedKey, 1);
                continue;
            }
            break;
        } while (true);

        // Read the reference mode
        if ($normalizedEntry['byRef']) {
            $parts = explode(' ', $normalizedKey, 2);
            if (count($parts) === 2) {
                if (!($parts[0] === 'rw' || $parts[0] === 'w' || $parts[0] === 'r')) {
                    $normalizedEntry['refMode'] = 'rw';
                } else {
                    $normalizedEntry['refMode'] = $parts[0];
                    $normalizedKey = $parts[1];
                }
            } else {
                $normalizedEntry['refMode'] = 'rw';
            }
        }
    
        // Strip prefixes.
        if (substr($normalizedKey, -1, 1) === "=") {
            $normalizedEntry['optional'] = true;
            $normalizedKey = substr($normalizedKey, 0, -1);
        }
    
        $normalizedEntry['name'] = $normalizedKey;
        $normalizedEntries[$normalizedKey] = $normalizedEntry;
    }
    
    return $normalizedEntries;
}
    
/**
 * @param non-empty-array<string|int, string> $baseParameters
 * @param non-empty-array<string|int, string> $customParameters
 * @return array<string|int, string>
 */
function assertEntryParameters(string $func, array $baseParameters, array $customParameters): array
{
    if ($func === 'max' || $func === 'min') {
        return $customParameters;
    }
    $denormalized = [assertTypeValidity($baseParameters[0] ?? "", $customParameters[0] ?? "", "Return $func")];

    $baseParameters = normalizeParameters($func, $baseParameters);
    $customParameters = normalizeParameters($func, $customParameters);

    $customParametersByVal = array_values($customParameters);

    /** @var array<int|string, array{byRef: bool, name?: string, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string}> $final */
    $final = [];
    $idx = 0;
    foreach ($baseParameters as $name => $parameter) {
        if ($parameter['variadic'] && count($customParameters) > $idx + 1) {
            // C variadics can require a first argument that reflection does not distinguish from the rest.
            foreach (array_slice($customParameters, $idx) as $customName => $customParameter) {
                $variadicBase = $parameter;
                $variadicBase['variadic'] = $customParameter['variadic'];
                $variadicBase['optional'] = $customParameter['optional'];
                $final[$customName] = assertParameter($func, $customName, $customParameter, $variadicBase);
            }
            break;
        }
        $positional = $customParametersByVal[$idx] ?? null;
        // a name reflection lacks renames the parameter at this position, so a later one may share this name
        if ($positional !== null && !isset($baseParameters[$positional['name'] ?? ""])) {
            $final[$name] = assertParameter($func, $name, $positional, $parameter);
        } elseif (isset($customParameters[$name])) {
            $final[$name] = assertParameter($func, $name, $customParameters[$name], $parameter);
        } elseif ($positional !== null) {
            $final[$name] = assertParameter($func, $name, $customParametersByVal[$idx], $parameter);
        } else {
            $final[$name] = $parameter;
        }
        $idx++;
    }

    foreach ($final as $key => $param) {
        if ($key === 0) {
            continue;
        }
        if (($param['refMode'] ?? 'rw') !== 'rw') {
            $key = "{$param['refMode']} $key";
        }
        if ($param['variadic']) {
            $key = "...$key";
        }
        if ($param['byRef']) {
            $key = "&$key";
        }
        if ($param['optional']) {
            $key = "$key=";
        }
        $denormalized[$key] = $param['type'];
    }

    return $denormalized;
}
    
/**
 * @param array{
 *      byRef: bool,
 *      name?: string,
 *      refMode: 'rw'|'w'|'r',
 *      variadic: bool,
 *      optional: bool,
 *      type: string
 * } $custom
 * @param array{
 *      byRef: bool,
 *      name?: string,
 *      refMode: 'rw'|'w'|'r',
 *      variadic: bool,
 *      optional: bool,
 *      type: string
 * } $base
 * @return array{
 *      byRef: bool,
 *      name?: string,
 *      refMode: 'rw'|'w'|'r',
 *      variadic: bool,
 *      optional: bool,
 *      type: string
 * }
 */
function assertParameter(string $func, string $paramName, array $custom, array $base): array
{
    if ($func !== 'version_compare') {
        $custom['optional'] = $base['optional'];
    }
    $custom['variadic'] = $base['variadic'];
    $custom['byRef'] = $base['byRef'];
    
    $custom['type'] = assertTypeValidity($base['type'], $custom['type'], "Param $func '{$paramName}'");

    return $custom;
}

function assertTypeValidity(string $base, string $custom, string $_msgPrefix): string
{
    $expectedType = Type::parseString($base);
    $callMapType = Type::parseString($custom === '' ? $base : $custom);
    
    $codebase = ProjectAnalyzer::getInstance()->getCodebase();
    try {
        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $callMapType,
            $expectedType,
            false,
            false,
            null,
            false,
            false,
        ) && !str_contains($custom, 'static')) {
            $custom = $expectedType->getId(true);
            $callMapType = $expectedType;
        }
    } catch (\Throwable) {
    }
    
    if ($expectedType->hasMixed()) {
        return $custom;
    }
    $callMapType = $callMapType->getBuilder();
    if ($expectedType->isNullable() !== $callMapType->isNullable()) {
        if ($expectedType->isNullable()) {
            $callMapType->addType(new TNull());
        } else {
            $callMapType->removeType('null');
        }
    }
    return $callMapType->getId(true);
}

/**
 * @param array<string, array<int|string, string>> $callMap
 */
function writeCallMap(string $file, array $callMap): void
{
    foreach ($callMap as &$entry) {
        if (isset($entry[-1]) && ($entry[0] ?? null) === $entry[-1]) {
            unset($entry[0]);
        }
    }
    unset($entry);

    file_put_contents($file, '<?php // phpcs:ignoreFile

return '.var_export($callMap, true).';');
}

/**
 * Writes the callmap version (e.g. 83) that introduced each key missing from the oldest callmap.
 *
 * @param array<int, array<string, mixed>> $callMaps the callmaps by version
 */
function writeCallMapIntroductions(string $file, array $callMaps): void
{
    ksort($callMaps);
    $oldest = array_key_first($callMaps);
    $introductions = [];
    foreach ($callMaps as $version => $callMap) {
        if ($version === $oldest) {
            continue;
        }
        foreach ($callMap as $key => $_) {
            if ($oldest !== null && !isset($callMaps[$oldest][$key])) {
                $introductions[$key] ??= $version;
            }
        }
    }
    ksort($introductions);

    file_put_contents($file, '<?php // phpcs:ignoreFile

return '.var_export($introductions, true).';');
}

/**
 * @template K as array-key
 * @template V
 * @param array<K, V> $a
 * @param array<K, V> $b
 * @return array<K, V>
 * @psalm-pure
 */
function get_changed_functions(array $a, array $b): array
{
    $changed_functions = [];

    foreach (array_intersect_key($a, $b) as $function_name => $a_data) {
        if (json_encode($b[$function_name]) !== json_encode($a_data)) {
            $changed_functions[$function_name] = $b[$function_name];
        }
    }

    return $changed_functions;
}

/**
 * @param array<array-key, Node> $statements
 * @return array<string, true>
 * @psalm-capabilities read-props
 */
function extractClassesFromStatements(array $statements): array
{
    $classes = [];
    foreach ($statements as $statement) {
        if ($statement instanceof Class_) {
            if ($statement->namespacedName !== null) {
                $classes[strtolower($statement->namespacedName->toString())] = true;
            }
        }
        if ($statement instanceof Namespace_) {
            $classes += extractClassesFromStatements($statement->stmts);
        }
    }

    return $classes;
}

/**
 * @param array<array-key, array|string> $array
 * @psalm-pure
 */
function serializeArray(array $array, string $prefix): string
{
    uksort(
        $array,
        fn(int|string $first, int|string $second): int => strtolower((string) $first) <=> strtolower((string) $second),
    );
    $result = "[\n";
    $localPrefix = $prefix . '    ';
    foreach ($array as $key => $value) {
        /** @var array<array-key, array|string>|string $value */
        $value = $value;
        $result .= $localPrefix . var_export((string) $key, true) . ' => ' .
            (is_array($value)
            ? serializeArray($value, $localPrefix)
            : var_export($value, true)) . ",\n";
    }
    $result .= $prefix . ']';

    return $result;
}
