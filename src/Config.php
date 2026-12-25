<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

class Config {
    /** @var array<string, mixed> */
    public array $plugin = [];

    public function __construct(string $pluginFilePath) {
        $this->plugin['name'] = "ha-comyli";
        $this->plugin['type'] = "comyli";
        $this->plugin['replaceReplace'] = "[" . $this->plugin['name'] . " id={{id}}]";

        $this->plugin['path'] = dirname($pluginFilePath);
        $this->plugin['url'] = plugin_dir_url($pluginFilePath);
    }

    /**
     * Iteratively removes opening and closing HTML wrapper tags (e.g. style, script) and trims the result.
     */
    public static function strip_tag_wrapper(string $input, string $tag): string {
        $pattern = '/<\/?\s*' . $tag . '\b[^>]*>/i';
        do {
            $prev = $input;
            $input = (string)preg_replace($pattern, '', $input);
        } while ($input !== $prev);
        return trim($input);
    }

    /**
     * Reads a scalar request value, applies wp_unslash(), and returns fallback for missing or non-scalar values.
     *
     * @param array<string|int, mixed> $source
     */
    public static function scalar_input(array $source, string $key, string $default = ''): string {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return $default;
        }
        return (string)wp_unslash((string)$source[$key]);
    }
}
