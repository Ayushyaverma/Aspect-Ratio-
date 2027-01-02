<?php
/**
 * What the team saves in /admin (D-230). It is kept beside the website's folder,
 * not in it: a new version of the site replaces that folder and never touches this
 * one, and nothing in here can be opened by its address.
 */
namespace AspectRatio;

ini_set('display_errors', '0');

const SITE = 'https://www.aspectratio.tech';

function folder(): string
{
    return dirname(__DIR__, 2) . '/aspect-ratio-content';
}

/** A saved file, or null when there is none: the site then shows its built-in content. */
function saved(string $name): ?array
{
    $v = json_decode((string) @file_get_contents(folder() . "/$name.json"), true);
    return is_array($v) ? $v : null;
}
