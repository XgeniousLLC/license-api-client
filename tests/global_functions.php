<?php

namespace {
    if (!function_exists('get_static_option')) {
        function get_static_option($optionName, $default = null)
        {
            return $GLOBALS['xg_test_static_options'][$optionName] ?? $default;
        }
    }

    if (!function_exists('update_static_option')) {
        function update_static_option($optionName, $value): bool
        {
            $GLOBALS['xg_test_static_options'][$optionName] = $value;

            return true;
        }
    }

    if (!function_exists('get_static_option_central')) {
        function get_static_option_central($optionName, $default = null)
        {
            return $GLOBALS['xg_test_central_options'][$optionName] ?? $default;
        }
    }
}

namespace Xgenious\XgApiClient {
    function request()
    {
        return new class {
            public function ip()
            {
                return '127.0.0.1';
            }
        };
    }
}
