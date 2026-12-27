<?php

declare(strict_types=1);

namespace Modulento\Core\Controller;

/**
 * Serves uploaded pictures from var/uploads, which is outside the web
 * root. Only files the upload code itself created can be requested: the
 * name is 32 random characters, so a picture of an unpublished offer is
 * reachable only by someone who was shown its address.
 */
final class MediaController extends Controller
{
    private const TYPES = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];

    public function offerImage(array $params): void
    {
        $this->send($this->app->offerImages->path((int) $params['id'], $params['file']));
    }

    public function avatar(array $params): void
    {
        $this->send($this->app->avatars->path($params['file']));
    }

    public function branding(array $params): void
    {
        $this->send($this->app->branding->path($params['file']));
    }

    public function library(array $params): void
    {
        $this->send($this->app->media->path($params['file']));
    }

    private function send(?string $file): void
    {
        if ($file === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '404';
            return;
        }

        $type = pathinfo($file, PATHINFO_EXTENSION);
        header('Content-Type: ' . self::TYPES[$type]);
        // The name is random and never reused, so the file never changes.
        header('Cache-Control: public, max-age=31536000, immutable');
        // An SVG opened on its own is a document: its styles may apply, nothing in it may run or load.
        header("Content-Security-Policy: default-src 'none'" . ($type === 'svg' ? "; style-src 'unsafe-inline'; img-src data:; font-src data:; sandbox" : ''));
        header('Content-Length: ' . filesize($file));
        readfile($file);
    }
}
