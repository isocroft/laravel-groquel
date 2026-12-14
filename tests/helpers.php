<?php

if (! function_exists('app')) {
    function app($abstract = null, array $parameters = [])
    {
        $container = \Illuminate\Container\Container::getInstance();

        return is_null($abstract)
            ? $container
            : $container->make($abstract, $parameters);
    }
}

if (! function_exists('request')) {
    function request($key = null, $default = null)
    {
        $request = \Illuminate\Container\Container::getInstance()->make('request');

        if (is_null($key)) {
            return $request;
        }

        if (is_array($key)) {
            return $request->only($key);
        }

        return $request->input($key, $default);
    }
}