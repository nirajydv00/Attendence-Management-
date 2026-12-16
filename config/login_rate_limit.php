<?php

function run_limited_login_attempt(
    string $clientIp,
    callable $authenticate,
    ?string $storageDirectory = null
): array {
    $storageDirectory ??= sys_get_temp_dir();
    $statePath = rtrim($storageDirectory, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'attendance-login-limit-'
        . hash('sha256', $clientIp)
        . '.json';
    $handle = fopen($statePath, 'c+');

    if ($handle === false) {
        error_log('Unable to open login rate-limit state.');
        throw new RuntimeException('Login rate limiting is unavailable.');
    }

    if (!chmod($statePath, 0600)) {
        fclose($handle);
        error_log('Unable to secure login rate-limit state.');
        throw new RuntimeException('Login rate limiting is unavailable.');
    }

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        error_log('Unable to lock login rate-limit state.');
        throw new RuntimeException('Login rate limiting is unavailable.');
    }

    try {
        rewind($handle);
        $contents = stream_get_contents($handle);

        if ($contents === false) {
            throw new RuntimeException('Unable to read login rate-limit state.');
        }

        $now = time();
        $state = $contents === ''
            ? ['attempts' => 0, 'window_started_at' => $now]
            : json_decode($contents, true);

        if (
            !is_array($state)
            || !isset($state['attempts'], $state['window_started_at'])
            || !is_int($state['attempts'])
            || !is_int($state['window_started_at'])
            || $state['attempts'] < 0
        ) {
            error_log('Invalid login rate-limit state.');
            throw new RuntimeException('Login rate limiting is unavailable.');
        }

        if (
            $now < $state['window_started_at']
            || $now - $state['window_started_at'] >= 900
        ) {
            $state = ['attempts' => 0, 'window_started_at' => $now];
        }

        if ($state['attempts'] >= 5) {
            return [
                'limited' => true,
                'user' => null,
                'retry_after' => max(
                    1,
                    $state['window_started_at'] + 900 - $now
                ),
            ];
        }

        $user = $authenticate();

        if ($user === null) {
            $state['attempts']++;
        } else {
            $state = ['attempts' => 0, 'window_started_at' => $now];
        }

        $encodedState = json_encode($state, JSON_THROW_ON_ERROR);
        rewind($handle);

        if (!ftruncate($handle, 0)) {
            throw new RuntimeException('Unable to write login rate-limit state.');
        }

        $bytesWritten = fwrite($handle, $encodedState);

        if (
            $bytesWritten !== strlen($encodedState)
            || !fflush($handle)
        ) {
            throw new RuntimeException('Unable to write login rate-limit state.');
        }

        return [
            'limited' => false,
            'user' => $user,
            'retry_after' => 0,
        ];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
