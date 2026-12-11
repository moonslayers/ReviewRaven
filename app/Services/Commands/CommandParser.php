<?php

namespace App\Services\Commands;

class CommandParser
{
    /**
     * Parse a PR comment body into a command.
     *
     * @return array{command: string, args: string}|null
     */
    public function parse(string $body): ?array
    {
        $firstLine = trim((string) strtok($body, "\n"));
        if ($firstLine === '') {
            return null;
        }

        $lower = strtolower($firstLine);
        foreach (['/help', '/update', '/ask'] as $command) {
            if ($lower === $command || str_starts_with($lower, $command.' ')) {
                $args = trim(substr($firstLine, strlen($command)));

                return ['command' => substr($command, 1), 'args' => $args];
            }
        }

        return null;
    }
}
