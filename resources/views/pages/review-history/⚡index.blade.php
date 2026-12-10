<?php

use App\Jobs\ReviewPullRequestJob;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Review History')] class extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public ?int $repositoryFilter = null;

    public function rerun(int $pullRequestId): void
    {
        $pr = PullRequest::with('repository.githubConnection')->findOrFail($pullRequestId);
        abort_unless($pr->repository?->githubConnection?->user_id === auth()->id(), 403);
        $this->authorize('update', $pr->repository->githubConnection);
        $pr->update(['last_reviewed_sha' => null, 'review_status' => 'pending']);
        ReviewPullRequestJob::dispatch($pullRequestId);
        Flux::toast(variant: 'success', text: __('Re-run enqueued.'));
    }

    public function runs()
    {
        return ReviewRun::query()
            ->with(['pullRequest.repository', 'aiProvider'])
            ->whereHas('pullRequest.repository.githubConnection', fn ($q) => $q->where('user_id', auth()->id()))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->repositoryFilter, fn ($q) => $q->whereHas('pullRequest', fn ($p) => $p->where('repository_id', $this->repositoryFilter)))
            ->latest('id')
            ->paginate(15);
    }

    public function repositories()
    {
        return Repository::query()->whereHas('githubConnection', fn ($q) => $q->where('user_id', auth()->id()))->orderBy('full_name')->get();
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading level="2">{{ __('Review History') }}</flux:heading>

    <div class="flex flex-wrap gap-3 items-end">
        <flux:select wire:model.live="statusFilter" :label="__('Status')">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach (['pending','running','completed','failed'] as $s)
                <flux:select.option value="{{ $s }}">{{ ucfirst($s) }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="repositoryFilter" :label="__('Repository')">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($this->repositories() as $r)
                <flux:select.option value="{{ $r->id }}">{{ $r->full_name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('PR') }}</flux:table.column>
            <flux:table.column>{{ __('Provider') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column>{{ __('Tokens in/out') }}</flux:table.column>
            <flux:table.column>{{ __('Cost') }}</flux:table.column>
            <flux:table.column>{{ __('Error') }}</flux:table.column>
            <flux:table.column>{{ __('Review') }}</flux:table.column>
            <flux:table.column>{{ __('Started') }}</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @foreach ($this->runs() as $run)
                <flux:table.row>
                    <flux:table.cell>
                        {{ $run->pullRequest?->repository?->full_name }} #{{ $run->pullRequest?->number }}
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $run->aiProvider?->name ?? '—' }} ({{ $run->model }})
                    </flux:table.cell>
                    <flux:table.cell>{{ $run->status }}</flux:table.cell>
                    <flux:table.cell>{{ $run->tokens_in ?? 0 }} / {{ $run->tokens_out ?? 0 }}</flux:table.cell>
                    <flux:table.cell>{{ number_format((float) $run->cost_estimate, 6) }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($run->error)
                            <span title="{{ $run->error }}">{{ \Illuminate\Support\Str::limit($run->error, 40) }}</span>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        @if ($run->github_review_id && $run->pullRequest?->repository)
                            <a href="https://github.com/{{ $run->pullRequest->repository->full_name }}/pull/{{ $run->pullRequest->number }}#pullrequestreview-{{ $run->github_review_id }}" target="_blank" rel="noopener">View</a>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $run->started_at?->diffForHumans() }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:button size="sm" wire:click="rerun({{ $run->pull_request_id }})">{{ __('Re-run') }}</flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>

    <div>{{ $this->runs()->links() }}</div>
</section>