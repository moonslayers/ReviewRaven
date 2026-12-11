<?php

namespace App\Services\Commands;

use App\Services\GitHub\GitHubCommentService;

class HelpCommandHandler
{
    public function handle(GitHubCommentService $commentService, string $owner, string $repo, int $prNumber): void
    {
        $commentService->publishReply($owner, $repo, $prNumber, $this->helpText());
    }

    private function helpText(): string
    {
        return "ReviewRaven commands (first line of a comment)\n\n"
            ."| Command | Description |\n|---|---|\n"
            ."| `/help` | Show available commands |\n"
            ."| `/update` | Force a new review (bypasses auto-review OFF) |\n"
            ."| `/ask <question>` | Ask a question about the PR |\n\n"
            ."Note: automatic review is ON by default; per-repo override / global setting. Use `/update` to trigger manually.\n";
    }
}
