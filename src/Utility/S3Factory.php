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
     * * @throws \InvalidArgumentException If credentials are missing.
     * @return S3Client
     */
    public static function create(): S3Client
    {
        $key = $_ENV['S3_ACCESS_KEY'] ?? null;
        $secret = $_ENV['S3_SECRET_KEY'] ?? null;

        if (!$key || !$secret) {
            throw new \InvalidArgumentException("S3 credentials missing in .env (S3_ACCESS_KEY/S3_SECRET_KEY)");
        }

        return new S3Client([
            'version' => 'latest',
            'region' => $_ENV['S3_REGION'] ?? 'ht2-storage',
            'endpoint' => $_ENV['S3_ENDPOINT'] ?? 'https://ht2-storage.n0c.com:5443',
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => $key,
                'secret' => $secret,
            ],
        ]);
    }
}