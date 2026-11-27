<?php

require_once __DIR__ . '/IndexBuilder.php';

final class IndexStore
{
    public static function load(array $config): array
    {
        $path = $config['paths']['index'];
        $storage = $config['paths']['storage'];

        if (!is_dir($storage) && !mkdir($storage, 0775, true) && !is_dir($storage)) {
            throw new RuntimeException('No se pudo crear el directorio de caché.');
        }

        $needsBuild = !is_file($path) || filemtime($path) < self::dataMtime($config);

        if (!$needsBuild) {
            $raw = file_get_contents($path);
            $index = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($index) && isset($index['docs'], $index['df'], $index['month_lists'])) {
                return $index;
            }
        }

        $builder = new IndexBuilder($config);
        $index = $builder->build();
        $encoded = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('No se pudo serializar el índice.');
        }

        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $encoded) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('No se pudo guardar el índice.');
        }

        return $index;
    }

    public static function rebuild(array $config): array
    {
        if (is_file($config['paths']['index'])) {
            @unlink($config['paths']['index']);
        }

        return self::load($config);
    }

    private static function dataMtime(array $config): int
    {
        $mtime = is_file($config['paths']['catalog']) ? (int) filemtime($config['paths']['catalog']) : 0;
        $files = glob($config['paths']['history'] . '/*.txt') ?: [];
        foreach ($files as $file) {
            $mtime = max($mtime, (int) filemtime($file));
        }

        $mtime = max($mtime, (int) @filemtime(__DIR__ . '/Text.php'));
        $mtime = max($mtime, (int) @filemtime(__DIR__ . '/IndexBuilder.php'));

        return $mtime;
    }
}
