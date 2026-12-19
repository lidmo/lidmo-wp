<?php

declare(strict_types=1);

/** Test stub of Contact Form 7's submission singleton. */
class WPCF7_Submission
{
    /** @var WPCF7_Submission|null */
    public static $instance = null;

    /** @var array<string, mixed>|null */
    public $posted = [];

    /** @var array<string, mixed> */
    public $meta = [];

    public function get_meta($name)
    {
        return $this->meta[$name] ?? null;
    }

    public static function get_instance()
    {
        return self::$instance;
    }

    public function get_posted_data()
    {
        return $this->posted;
    }
}
