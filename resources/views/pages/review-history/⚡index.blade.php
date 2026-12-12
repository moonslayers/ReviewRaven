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

    /**
     * Timestamp of the last Re-run dispatch. Keeps polling alive for a short
     * window while the queued job creates its ReviewRun row.
     */
    public ?int $awaitingRunSince = null;

    public ?int $selectedRunId = null;

    public function openDetail(int $runId): void
    {
        $run = ReviewRun::query()
            ->whereHas('pullRequest.repository.githubConnection', fn ($q) => $q->where('user_id', auth()->id()))
            ->findOrFail($runId);

        $this->authorize('update', $run->pullRequest->repository->githubConnection);

        $this->selectedRunId = $runId;
        Flux::modal('run-detail')->show();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedRepositoryFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->statusFilter = '';
        $this->repositoryFilter = null;
        $this->resetPage();
    }

    public function rerun(int $pullRequestId): void
    {
        $pr = PullRequest::with('repository.githubConnection')->findOrFail($pullRequestId);
        abort_unless($pr->repository?->githubConnection?->user_id === auth()->id(), 403);
        $this->authorize('update', $pr->repository->githubConnection);
        $pr->update(['last_reviewed_sha' => null, 'review_status' => \App\Enums\PullRequestReviewStatus::Pending]);
        ReviewPullRequestJob::dispatch($pullRequestId);
        $this->awaitingRunSince = now()->timestamp;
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

    public function hasActiveRuns(): bool
    {
        $awaitingRun = $this->awaitingRunSince !== null
            && now()->timestamp - $this->awaitingRunSince < 120;

        return $awaitingRun || ReviewRun::query()
            ->whereIn('status', [\App\Enums\ReviewRunStatus::Pending, \App\Enums\ReviewRunStatus::Running])
            ->whereHas('pullRequest.repository.githubConnection', fn ($q) => $q->where('user_id', auth()->id()))
            ->when($this->repositoryFilter, fn ($q) => $q->whereHas('pullRequest', fn ($p) => $p->where('repository_id', $this->repositoryFilter)))
            ->exists();
    }
}; ?>

@php
    $runs = $this->runs();
    $hasActiveRuns = $this->hasActiveRuns();
    $filtersApplied = $this->statusFilter !== '' || $this->repositoryFilter !== null;
@endphp

<section class="w-full space-y-6">
    <x-ui.page-header
        :title="__('Review History')"
        :description="__('Every review run across your repositories, newest first.')"
    >
        <x-slot:actions>
            @if ($hasActiveRuns)
                <flux:badge color="green" size="sm">
                    <span class="size-1.5 shrink-0 animate-pulse rounded-full bg-current" aria-hidden="true"></span>
                    {{ __('Live') }}
                </flux:badge>
            @endif

            <x-ui.loading inline wire:loading.delay.short wire:target="$refresh" :label="__('Updating…')" />
        </x-slot:actions>
    </x-ui.page-header>

    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
        <flux:select wire:model.live="statusFilter" :label="__('Status')" class="sm:w-44">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach (['pending','running','completed','failed'] as $s)
                <flux:select.option value="{{ $s }}">{{ ucfirst($s) }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="repositoryFilter" :label="__('Repository')" class="sm:w-64">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($this->repositories() as $r)
                <flux:select.option value="{{ $r->id }}">{{ $r->full_name }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($filtersApplied)
            <flux:button variant="subtle" size="sm" icon="x-mark" wire:click="clearFilters">
                {{ __('Clear filters') }}
            </flux:button>
        @endif
    </div>

    <div class="relative" @if ($hasActiveRuns) wire:poll.10s.visible @endif>
        <div
            class="pointer-events-none absolute inset-0 z-10 flex items-start justify-center rounded-xl bg-white/70 p-6 opacity-0 backdrop-blur-[1px] transition-opacity duration-150 dark:bg-zinc-900/70"
            wire:loading.class.delay.short="opacity-100"
            wire:loading.class.remove.delay.short="opacity-0"
            wire:target="$refresh"
            aria-hidden="true"
        >
            <x-ui.skeleton-table :rows="6" :columns="6" :header="false" class="w-full" />
        </div>

        <flux:table :paginate="$runs">
            <flux:table.columns>
                <flux:table.column class="w-[13rem]">{{ __('Pull request') }}</flux:table.column>
                <flux:table.column class="w-[11rem]">{{ __('Provider') }}</flux:table.column>
                <flux:table.column class="w-[7rem]">{{ __('Status') }}</flux:table.column>
                <flux:table.column class="w-[6.5rem]">{{ __('Tokens') }}</flux:table.column>
                <flux:table.column class="w-[5rem]">{{ __('Cost') }}</flux:table.column>
                <flux:table.column class="w-[11rem]">{{ __('Error') }}</flux:table.column>
                <flux:table.column class="w-[5rem]">{{ __('Review') }}</flux:table.column>
                <flux:table.column class="w-[8rem]">{{ __('Started') }}</flux:table.column>
                <flux:table.column class="w-[7rem]"></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($runs as $run)
                    <flux:table.row wire:key="run-{{ $run->id }}">
                        <flux:table.cell>
                            <div class="flex min-w-0 flex-col">
                                <span class="truncate text-xs text-zinc-500 dark:text-zinc-400" title="{{ $run->pullRequest?->repository?->full_name }}">
                                    {{ $run->pullRequest?->repository?->full_name ?? '—' }}
                                </span>
                                <span class="font-medium text-zinc-800 dark:text-zinc-100">
                                    #{{ $run->pullRequest?->number ?? '—' }}
                                </span>
                            </div>
                        </flux:table.cell>

                        <flux:table.cell>
                            <div class="flex min-w-0 flex-col">
                                <span class="truncate font-medium text-zinc-800 dark:text-zinc-100">
                                    {{ $run->aiProvider?->name ?? '—' }}
                                </span>
                                <span class="truncate font-mono text-xs text-zinc-500 dark:text-zinc-400" title="{{ $run->model }}">
                                    {{ $run->model }}
                                </span>
                            </div>
                        </flux:table.cell>

                        <flux:table.cell>
                            <x-ui.status-badge :status="$run->status" />
                        </flux:table.cell>

                        <flux:table.cell>
                            <x-format.tokens :input="$run->tokens_in" :output="$run->tokens_out" class="tabular-nums" />
                        </flux:table.cell>

                        <flux:table.cell>
                            <x-format.cost :value="$run->cost_estimate" class="tabular-nums" />
                        </flux:table.cell>

                        <flux:table.cell>
                            @if ($run->error)
                                <flux:tooltip>
                                    <span class="flex max-w-full cursor-help items-center gap-1 text-xs text-red-600 dark:text-red-400" tabindex="0">
                                        <flux:icon name="exclamation-triangle" variant="micro" class="size-4 shrink-0" />
                                        <span class="truncate">{{ \Illuminate\Support\Str::limit($run->error, 60) }}</span>
                                    </span>
                                    <flux:tooltip.content class="max-h-64 max-w-sm overflow-auto whitespace-normal break-words">
                                        {{ $run->error }}
                                    </flux:tooltip.content>
                                </flux:tooltip>
                            @else
                                <span class="text-zinc-400 dark:text-zinc-500">—</span>
                            @endif
                        </flux:table.cell>

                        <flux:table.cell>
                            @if ($run->github_review_id && $run->pullRequest?->repository)
                                <flux:button
                                    size="sm"
                                    variant="subtle"
                                    icon="arrow-top-right-on-square"
                                    :href="'https://github.com/'.$run->pullRequest->repository->full_name.'/pull/'.$run->pullRequest->number.'#pullrequestreview-'.$run->github_review_id"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :aria-label="__('View review on GitHub')"
                                    :title="__('View review on GitHub')"
                                />
                            @else
                                <span class="text-zinc-400 dark:text-zinc-500">—</span>
                            @endif
                        </flux:table.cell>

                        <flux:table.cell>
                            <div class="flex flex-col text-xs">
                                <x-format.time-ago :value="$run->started_at" class="text-zinc-600 dark:text-zinc-300" />
                                @if ($run->started_at)
                                    <x-format.duration :from="$run->started_at" :to="$run->finished_at" class="text-zinc-400 dark:text-zinc-500" />
                                @endif
                            </div>
                        </flux:table.cell>

                        <flux:table.cell class="flex items-center gap-1">
                            <flux:button
                                size="sm"
                                variant="subtle"
                                icon="eye"
                                wire:click="openDetail({{ $run->id }})"
                                :aria-label="__('View details')"
                            />
                            <flux:button
                                size="sm"
                                variant="subtle"
                                wire:click="rerun({{ $run->pull_request_id }})"
                                wire:loading.attr="disabled"
                                wire:target="rerun({{ $run->pull_request_id }})"
                            >
                                <span wire:loading.remove wire:target="rerun({{ $run->pull_request_id }})">{{ __('Re-run') }}</span>
                                <span wire:loading wire:target="rerun({{ $run->pull_request_id }})" class="inline-flex items-center gap-1">
                                    <flux:icon name="arrow-path" variant="micro" class="animate-spin" />
                                    {{ __('Queued…') }}
                                </span>
                            </flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row wire:key="review-history-empty">
                        <flux:table.cell colspan="9" class="py-6">
                            @if ($filtersApplied)
                                <x-ui.empty-state
                                    compact
                                    icon="funnel"
                                    :title="__('No runs match these filters')"
                                    :description="__('Try clearing the status or repository filter.')"
                                />
                            @else
                                <x-ui.empty-state
                                    compact
                                    icon="clock"
                                    :title="__('No review runs yet')"
                                    :description="__('Runs will appear here as your pull requests are reviewed.')"
                                />
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>

    @php
        $selectedRun = $this->selectedRunId
            ? ReviewRun::query()->with(['pullRequest.repository', 'aiProvider'])->find($this->selectedRunId)
            : null;
    @endphp

    <flux:modal name="run-detail" class="md:w-2xl">
        @if ($selectedRun)
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Review run details') }}</flux:heading>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.status-badge :status="$selectedRun->status" />
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Repository') }}</flux:text>
                        <div class="font-medium">
                            {{ $selectedRun->pullRequest?->repository?->full_name ?? '—' }}
                            #{{ $selectedRun->pullRequest?->number ?? '—' }}
                        </div>
                        @if ($selectedRun->pullRequest?->repository)
                            <a href="https://github.com/{{ $selectedRun->pullRequest->repository->full_name }}/pull/{{ $selectedRun->pullRequest->number }}" target="_blank" rel="noopener" class="text-sm text-blue-600">{{ __('Open on GitHub') }}</a>
                        @endif
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Provider / model') }}</flux:text>
                        <div class="font-medium">{{ $selectedRun->aiProvider?->name ?? '—' }}</div>
                        <div class="font-mono text-xs">{{ $selectedRun->model }}</div>
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Head SHA') }}</flux:text>
                        <div class="font-mono text-xs">{{ $selectedRun->head_sha ?? '—' }}</div>
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('GitHub review') }}</flux:text>
                        @if ($selectedRun->github_review_id && $selectedRun->pullRequest?->repository)
                            <a href="https://github.com/{{ $selectedRun->pullRequest->repository->full_name }}/pull/{{ $selectedRun->pullRequest->number }}#pullrequestreview-{{ $selectedRun->github_review_id }}" target="_blank" rel="noopener" class="text-sm text-blue-600">{{ $selectedRun->github_review_id }}</a>
                        @else
                            <div>—</div>
                        @endif
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Started') }}</flux:text>
                        <div><x-format.time-ago :value="$selectedRun->started_at" /></div>
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Finished') }}</flux:text>
                        <div><x-format.time-ago :value="$selectedRun->finished_at" /></div>
                        @if ($selectedRun->started_at)
                            <div><x-format.duration :from="$selectedRun->started_at" :to="$selectedRun->finished_at" /></div>
                        @endif
                    </div>
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Tokens / cost') }}</flux:text>
                        <div><x-format.tokens :input="$selectedRun->tokens_in" :output="$selectedRun->tokens_out" /></div>
                        <div><x-format.cost :value="$selectedRun->cost_estimate" /></div>
                    </div>
                </div>

                @if ($selectedRun->summary)
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Summary') }}</flux:text>
                        <div class="whitespace-pre-wrap text-sm">{{ $selectedRun->summary }}</div>
                    </div>
                @endif

                @if ($selectedRun->error)
                    <div>
                        <flux:text size="sm" variant="subtle">{{ __('Error') }}</flux:text>
                        <div class="max-h-64 overflow-auto whitespace-pre-wrap rounded bg-red-50 p-3 text-xs text-red-700 dark:bg-red-950 dark:text-red-300">{{ $selectedRun->error }}</div>
                    </div>
                @endif

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
