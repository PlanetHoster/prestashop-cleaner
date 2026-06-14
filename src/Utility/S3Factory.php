<?php

namespace App\Utility;

use Aws\S3\S3Client;

/**
 * Class S3Factory
 * Factory for creating AWS S3 Client instances.
 */
class S3Factory
{
    /**
     * Creates a pre-configured S3 client.
     *
     * @return S3Client The initialized AWS S3 Client environment.
     * @throws \InvalidArgumentException If credentials or endpoint configuration keys are missing.
     */
    public static function create(): S3Client
    {
        $key = $_ENV['S3_ACCESS_KEY'] ?? null;
        $secret = $_ENV['S3_SECRET_KEY'] ?? null;

        if (!$key || !$secret) {
            throw new \InvalidArgumentException("S3 credentials missing in .env (S3_ACCESS_KEY/S3_SECRET_KEY)");
        }

        $region = $_ENV['S3_REGION'] ?? null;
        $endpoint = $_ENV['S3_ENDPOINT'] ?? null;

        if (!$region || !$endpoint) {
            throw new \InvalidArgumentException("S3 endpoint missing in .env (S3_REGION/S3_ENDPOINT)");
        }

        return new S3Client([
            'version' => 'latest',
            'region' => $region,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => $key,
                'secret' => $secret,
            ],
        ]);
    }
}