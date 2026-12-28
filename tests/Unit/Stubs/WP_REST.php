<?php

declare(strict_types=1);

// Minimal WordPress REST stand-ins for the unit suite.

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /** @var string */
        private $body;
        /** @var array<string, string> */
        private $headers;

        /** @param array<string, string> $headers */
        public function __construct(string $body = '', array $headers = [])
        {
            $this->body    = $body;
            $this->headers = $headers;
        }

        public function get_body(): string
        {
            return $this->body;
        }

        public function get_header(string $name): ?string
        {
            return $this->headers[$name] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        /** @var mixed */
        private $data;
        /** @var int */
        private $status;

        public function __construct($data = null, int $status = 200)
        {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}
