<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

if (!class_exists('XAGIO_S3')) {

    class XAGIO_S3
    {

        /**
         * @var string AWS Access Key ID
         */
        protected $access_key;

        /**
         * @var string AWS Secret Access Key
         */
        protected $secret_key;

        /**
         * @var string AWS Region (e.g. "us-east-2")
         */
        protected $region;

        /**
         * @var string S3 Bucket Name
         */
        protected $bucket;

        /**
         * @var string S3 Service Name
         */
        protected $service = 's3';

        /**
         * Constructor.
         *
         * @param string $access_key AWS Access Key ID.
         * @param string $secret_key AWS Secret Access Key.
         * @param string $region AWS Region (e.g. "us-east-2").
         * @param string $bucket S3 Bucket Name.
         */
        public function __construct(
            string $access_key = 'AKIASOPBCLRDQ7VEN3MN',
            string $secret_key = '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',
            string $region = 'us-east-2',
            string $bucket = 'mbs-test-bucket'
        )
        {
            $this->access_key = $access_key;
            $this->secret_key = $secret_key;
            $this->region     = $region;
            $this->bucket     = $bucket;
        }

        /**
         * List files in the S3 bucket (using ListObjectsV2).
         *
         * @param string $path Optional "folder" prefix. e.g. 'myfolder'
         * @return array|WP_Error An array of file keys (and details) or WP_Error on failure.
         */
        public function list_files($path = '')
        {
            $method = 'GET';
            $base_query = 'list-type=2';

            // If path is not empty, rawurlencode it, including the trailing slash
            if ( $path ) {
                $path = trim( $path, '/' ); // remove leading/trailing slashes
                // Now encode the entire thing + slash
                // e.g. dev-branko_sparkcan_com becomes dev-branko_sparkcan_com%2F
                $prefix_encoded = rawurlencode( $path ) ;
                // Build final query
                $base_query .= '&prefix=' . $prefix_encoded;
            }

            // e.g. "/?list-type=2&prefix=dev-branko_sparkcan_com%2F"
            $uri  = '/?' . $base_query;
            $host = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';

            $response = $this->do_request( $method, $host, $uri );

            if (is_wp_error($response)) {
                return $response;
            }

            // Parse XML response
            $body   = wp_remote_retrieve_body($response);
            $status = wp_remote_retrieve_response_code($response);

            if (200 !== $status) {
                return new WP_Error('s3_list_error', 'Failed to list S3 objects. HTTP Status: ' . $status);
            }

            // Convert XML to an array of objects
            $xml     = simplexml_load_string($body);
            $results = [];

            if (isset($xml->Contents)) {
                foreach ($xml->Contents as $content) {
                    $results[] = [
                        'Key'          => (string)$content->Key,
                        'LastModified' => (string)$content->LastModified,
                        'Size'         => (int)$content->Size,
                    ];
                }
            }

            // If a path was requested and NO objects found, create an empty "folder" object
            if (!empty($path) && empty($results)) {
                $this->create_folder($path);
            }

            return $results;
        }

        /**
         * Create a zero-byte "folder" object in S3 (e.g., "myfolder/").
         *
         * @param string $folder The folder name (without trailing slash).
         * @return bool|WP_Error True on success, WP_Error on failure.
         */
        public function create_folder( $folder ) {
            // Ensure it ends with "/" so S3 recognizes a "folder"
            $folder = trim( $folder, '/' ) . '/';

            $method = 'PUT';
            $uri    = '/' . $folder;  // e.g. "/myfolder/"
            $host   = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';

            // Zero-byte body
            $body = '';

            // Add the required headers
            $extra_headers = [
                'Content-Type'   => 'application/x-directory',
                'Content-Length' => '0', // <-- FIX: explicit zero length
            ];

            $response = $this->do_request( $method, $host, $uri, $extra_headers, $body );
            if ( is_wp_error( $response ) ) {
                return $response;
            }

            $status = wp_remote_retrieve_response_code( $response );
            if ( 200 !== $status && 201 !== $status ) {
                return new WP_Error( 's3_folder_create_error', 'Failed to create folder. HTTP Status: ' . $status );
            }

            return true;
        }


        /**
         * Download a file from the S3 bucket.
         *
         * @param string $key The object key in S3 (e.g., "myfolder/image.jpg").
         * @param string $local_path Local path to save the downloaded file.
         * @return bool|WP_Error True on success, WP_Error on failure.
         */
        public function download_file($key, $local_path)
        {
            $method = 'GET';
            $uri    = '/' . ltrim($key, '/');
            $host   = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';

            $response = $this->do_request($method, $host, $uri);
            if (is_wp_error($response)) {
                return $response;
            }

            $status = wp_remote_retrieve_response_code($response);
            if (200 !== $status) {
                return new WP_Error('s3_download_error', 'Failed to download file. HTTP Status: ' . $status);
            }

            $body = wp_remote_retrieve_body($response);
            if (!xagio_file_put_contents($local_path, $body)) {
                return new WP_Error('file_write_error', 'Failed to write file to local path.');
            }

            return true;
        }

        /****
         * Generate a presigned URL to download an S3 object.
         *
         * @param string $key     The S3 object key (e.g. "myfolder/image.jpg").
         * @param int    $expires Time in seconds until the presigned URL expires (default 3600 = 1 hour).
         *
         * @return string|WP_Error A usable URL if successful, WP_Error on failure.
         */
        public function get_download_link($key, $expires = 3600)
        {
            $method  = 'GET';
            $host    = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';
            $uri     = '/' . ltrim($key, '/');

            $amz_date = gmdate('Ymd\THis\Z');
            $date     = gmdate('Ymd');

            $algorithm        = 'AWS4-HMAC-SHA256';
            $credential_scope = "{$date}/{$this->region}/{$this->service}/aws4_request";

            // DON'T rawurlencode() here! Let http_build_query do it once.
            $credential = "{$this->access_key}/{$credential_scope}";
            $signed_headers = 'host';

            // We'll do "UNSIGNED-PAYLOAD" for GET requests
            $query_params = [
                'X-Amz-Algorithm'      => $algorithm,
                'X-Amz-Content-Sha256' => 'UNSIGNED-PAYLOAD',
                'X-Amz-Credential'     => $credential,   // no manual encoding
                'X-Amz-Date'           => $amz_date,
                'X-Amz-Expires'        => $expires,
                'X-Amz-SignedHeaders'  => $signed_headers,
            ];

            // Sort the params
            ksort($query_params);

            // Build canonical query string
            // Using RFC3986 so it encodes e.g. '/' as '%2F'
            $canonical_query_str = http_build_query($query_params, '', '&', PHP_QUERY_RFC3986);

            // Next lines for canonical request
            $canonical_headers_str = "host:{$host}\n";
            $payload_hash          = 'UNSIGNED-PAYLOAD';

            $canonical_request = implode("\n", [
                $method,
                $uri,
                $canonical_query_str,
                $canonical_headers_str,
                $signed_headers,
                $payload_hash,
            ]);

            // String to sign
            $string_to_sign = implode("\n", [
                $algorithm,
                $amz_date,
                $credential_scope,
                hash('sha256', $canonical_request),
            ]);

            // Sign
            $signing_key = $this->get_signing_key($this->secret_key, $date, $this->region, $this->service);
            $signature   = hash_hmac('sha256', $string_to_sign, $signing_key);

            // Final param
            $signed_query = $canonical_query_str . '&X-Amz-Signature=' . $signature;

            // Build final URL
            $url = "https://{$host}{$uri}?{$signed_query}";
            return $url;
        }

        /**
         * Remove (delete) a file from the S3 bucket.
         *
         * @param string $key The object key in S3.
         * @return bool|WP_Error True on success, WP_Error on failure.
         */
        public function remove_file($key)
        {
            $method = 'DELETE';
            $uri    = '/' . ltrim($key, '/');
            $host   = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';

            $response = $this->do_request($method, $host, $uri);
            if (is_wp_error($response)) {
                return $response;
            }

            $status = wp_remote_retrieve_response_code($response);
            // S3 returns 204 (No Content) or 200 (OK) on successful DELETE
            if (204 !== $status && 200 !== $status) {
                return new WP_Error('s3_delete_error', 'Failed to delete file. HTTP Status: ' . $status);
            }

            return true;
        }

        /**
         * Upload a file to the S3 bucket (simple single-part upload).
         *
         * @param string $local_path The local file path to upload.
         * @param string $key The desired S3 object key (e.g., "myfolder/image.jpg").
         * @return bool|WP_Error True on success, WP_Error on failure.
         */
        public function upload_file($local_path, $key)
        {
            if (!file_exists($local_path)) {
                return new WP_Error('file_not_found', 'Local file does not exist: ' . $local_path);
            }

            $method = 'PUT';
            $uri    = '/' . ltrim($key, '/');
            $host   = $this->bucket . '.s3.' . $this->region . '.amazonaws.com';

            // Read file contents
            $body = xagio_file_get_contents($local_path);
            $type = wp_check_filetype($local_path);
            $mime = !empty($type['type']) ? $type['type'] : 'application/octet-stream';

            $extra_headers = [
                'Content-Type' => $mime,
            ];

            $response = $this->do_request($method, $host, $uri, $extra_headers, $body);
            if (is_wp_error($response)) {
                return $response;
            }

            $status = wp_remote_retrieve_response_code($response);
            if (200 !== $status) {
                return new WP_Error('s3_upload_error', 'Failed to upload file. HTTP Status: ' . $status);
            }

            return true;
        }

        /**
         * Perform an AWS SigV4-signed HTTP request to S3 using WordPress HTTP API.
         *
         * @param string $method HTTP method (GET, PUT, DELETE, etc).
         * @param string $host S3 endpoint (e.g., "mybucket.s3.us-east-2.amazonaws.com").
         * @param string $uri The request path (e.g., "/file.txt" or "/?list-type=2").
         * @param array $extra_headers Additional headers to include in the request.
         * @param string $body The request body content (if any).
         * @return array|WP_Error Response or WP_Error on failure.
         */
        protected function do_request($method, $host, $uri, $extra_headers = [], $body = '')
        {
            // (1) Timestamps
            $amz_date = gmdate('Ymd\THis\Z'); // e.g. 20241227T141305Z
            $date     = gmdate('Ymd');        // e.g. 20241227

            // (2) Parse path & query from $uri
            $parsed          = wp_parse_url($uri);
            $canonical_uri   = isset($parsed['path']) ? $parsed['path'] : '/';
            $canonical_uri   = $canonical_uri ?: '/';
            $canonical_query = isset($parsed['query']) ? $parsed['query'] : '';

            // (3) Build a list (array) of lowercase canonical headers
            // We'll add our base headers first, in lowercase
            $payload_hash = hash('sha256', $body);

            // Combine base headers and extra headers in an array
            // with *lowercase* keys for canonical representation
            $all_canonical_headers = [
                'host'                  => $host,
                'x-amz-content-sha256'  => $payload_hash,
                'x-amz-date'            => $amz_date,
            ];

            // (4) Merge any extra headers (lowercase the keys, trim the values)
            foreach ($extra_headers as $header_key => $header_val) {
                $lower_key = strtolower($header_key);
                $all_canonical_headers[$lower_key] = trim($header_val);
            }

            // (5) Sort headers by key (alphabetically)
            ksort($all_canonical_headers);

            // (6) Build the canonical headers string + signed headers list
            //    in alphabetical order
            $canonical_headers_str = '';
            $signed_headers_arr    = [];

            foreach ($all_canonical_headers as $k => $v) {
                $canonical_headers_str .= $k . ':' . $v . "\n";
                $signed_headers_arr[] = $k; // We'll join these with ';' below
            }

            $signed_headers = implode(';', $signed_headers_arr);

            // (7) Build the canonical request
            $canonical_request = implode("\n", [
                $method,
                $canonical_uri,
                $canonical_query,
                $canonical_headers_str,
                $signed_headers,
                $payload_hash,
            ]);

            // (8) String to sign
            $algorithm        = 'AWS4-HMAC-SHA256';
            $credential_scope = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';
            $string_to_sign   = implode("\n", [
                $algorithm,
                $amz_date,
                $credential_scope,
                hash('sha256', $canonical_request),
            ]);

            // (9) Calculate signature
            $signing_key = $this->get_signing_key($this->secret_key, $date, $this->region, $this->service);
            $signature   = hash_hmac('sha256', $string_to_sign, $signing_key);

            // (10) Authorization header
            $auth_header = sprintf(
                '%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                $algorithm,
                $this->access_key,
                $credential_scope,
                $signed_headers,
                $signature
            );

            // (11) Build final HTTP headers
            // For the actual request, we can keep the original case if we want
            $headers = [
                'Host'                 => $host,
                'x-amz-date'           => $amz_date,
                'x-amz-content-sha256' => $payload_hash,
                'Authorization'        => $auth_header,
            ];

            // Merge in extra headers exactly as user provided
            foreach ($extra_headers as $k => $v) {
                $headers[$k] = $v;
            }

            // (12) Build final endpoint
            $endpoint = 'https://' . $host . $canonical_uri;
            if ($canonical_query) {
                $endpoint .= '?' . $canonical_query;
            }

            // (13) Dispatch request
            $args = [
                'method'  => $method,
                'headers' => $headers,
                'body'    => $body,
            ];

            $response = wp_remote_request($endpoint, $args);
            if (is_wp_error($response)) {
                return $response;
            }

            return $response;
        }


        /**
         * Generate AWS Signature Version 4 signing key.
         *
         * @param string $secret_key
         * @param string $date_stamp (e.g. '20241227')
         * @param string $region
         * @param string $service
         * @return string Binary signing key
         */
        protected function get_signing_key($secret_key, $date_stamp, $region, $service)
        {
            $k_date    = hash_hmac('sha256', $date_stamp, 'AWS4' . $secret_key, true);
            $k_region  = hash_hmac('sha256', $region, $k_date, true);
            $k_service = hash_hmac('sha256', $service, $k_region, true);
            $k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
            return $k_signing;
        }
    }
}
