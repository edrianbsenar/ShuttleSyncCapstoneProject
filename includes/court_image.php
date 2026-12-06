<?php
// includes/court_image.php
// Picks a random court photo for the authentication side panels.
//
// The optimized/*.jpg files are downscaled versions of the full-size uploads in
// img/courts/ so the login and register pages stay fast. If they have not been
// generated yet, we fall back to img/courts/court.jpg.

if (!function_exists('hp_random_court_image')) {
    function hp_random_court_image(): string
    {
        static $chosen = null;

        if ($chosen !== null) {
            return $chosen;
        }

        $dir = __DIR__ . '/../img/courts/optimized';
        $files = glob($dir . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];

        if ($files) {
            $file = $files[array_rand($files)];
            $chosen = '/img/courts/optimized/' . rawurlencode(basename($file));
            return $chosen;
        }

        $fallback = __DIR__ . '/../img/courts/court.jpg';
        $chosen = is_file($fallback) ? '/img/courts/court.jpg' : '';

        return $chosen;
    }
}
