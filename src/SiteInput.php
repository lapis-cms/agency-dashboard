<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use InvalidArgumentException;
use Lapis\Support\SafeUrl;

use function in_array;
use function is_string;
use function mb_strlen;
use function parse_url;
use function preg_replace;
use function rtrim;
use function strtolower;
use function strtr;
use function substr;
use function Tempest\Intl\translate;
use function trim;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Validates and normalizes site names, slugs and base URLs for the agency dashboard.
 */
final class SiteInput
{
    /** Accented Latin characters mapped to ASCII for readable slugs. */
    private const array ACCENTS = [
        'á' => 'a',
        'à' => 'a',
        'â' => 'a',
        'ä' => 'a',
        'ã' => 'a',
        'å' => 'a',
        'é' => 'e',
        'è' => 'e',
        'ê' => 'e',
        'ë' => 'e',
        'í' => 'i',
        'ì' => 'i',
        'î' => 'i',
        'ï' => 'i',
        'ó' => 'o',
        'ò' => 'o',
        'ô' => 'o',
        'ö' => 'o',
        'õ' => 'o',
        'ő' => 'o',
        'ú' => 'u',
        'ù' => 'u',
        'û' => 'u',
        'ü' => 'u',
        'ű' => 'u',
        'ç' => 'c',
        'ñ' => 'n',
        'ý' => 'y',
        'ÿ' => 'y',
        'ß' => 'ss',
        'Á' => 'a',
        'À' => 'a',
        'Â' => 'a',
        'Ä' => 'a',
        'Ã' => 'a',
        'Å' => 'a',
        'É' => 'e',
        'È' => 'e',
        'Ê' => 'e',
        'Ë' => 'e',
        'Í' => 'i',
        'Ì' => 'i',
        'Î' => 'i',
        'Ï' => 'i',
        'Ó' => 'o',
        'Ò' => 'o',
        'Ô' => 'o',
        'Ö' => 'o',
        'Õ' => 'o',
        'Ő' => 'o',
        'Ú' => 'u',
        'Ù' => 'u',
        'Û' => 'u',
        'Ü' => 'u',
        'Ű' => 'u',
        'Ç' => 'c',
        'Ñ' => 'n',
        'Ý' => 'y',
    ];

    /**
     * Trims and validates a site display name.
     *
     * @throws InvalidArgumentException when empty or longer than 160 characters
     */
    public static function name(string $name): string
    {
        $clean = trim($name);

        if ('' === $clean || mb_strlen($clean) > 160) {
            throw new InvalidArgumentException(translate('agency.error_invalid_name'));
        }

        return $clean;
    }

    /**
     * Validates and normalizes an http(s) site base URL.
     *
     * @throws InvalidArgumentException when the URL is not a valid http(s) address
     */
    public static function url(string $url): string
    {
        $trimmed = rtrim(trim($url), characters: '/');
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = parse_url($trimmed, PHP_URL_HOST);

        if ('' === $trimmed || mb_strlen($trimmed) > 255 || ! SafeUrl::isSafe($trimmed) || ! in_array($scheme, ['http', 'https'], strict: true) || ! is_string($host)) {
            throw new InvalidArgumentException(translate('agency.error_invalid_url'));
        }

        return $trimmed;
    }

    /**
     * Turns a site name into a URL-safe slug (up to 80 characters).
     *
     * @throws InvalidArgumentException when no alphanumeric characters remain
     */
    public static function slug(string $name): string
    {
        $ascii = strtolower(strtr($name, self::ACCENTS));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', replacement: '-', subject: $ascii), characters: '-');
        $slug = rtrim(substr($slug, offset: 0, length: 80), characters: '-');

        if ('' === $slug) {
            throw new InvalidArgumentException(translate('agency.error_invalid_name'));
        }

        return $slug;
    }
}
