@props([
    /** @var array{package: \App\Models\Product, savings_cents: int, covered_names: array<int, string>}|null */
    'suggestion' => null,
    'switchedPackageName' => null,
])

{{-- Rendered inside the checkout wizard, whose actions the buttons call. --}}
@if ($switchedPackageName)
    <div class="mt-6 flex items-start gap-3 rounded-xl border border-brand-200 bg-brand-50 p-4 text-sm text-brand-900" role="status">
        <flux:icon.check-circle class="mt-0.5 size-5 shrink-0 text-brand-700" />
        <p>{{ __('You\'re now on the :package package. Everything you chose is still selected.', ['package' => $switchedPackageName]) }}</p>
    </div>
@elseif ($suggestion)
    <div class="mt-6 flex items-start gap-3 rounded-xl border border-zinc-200 bg-zinc-50 p-4" wire:key="package-savings-{{ $suggestion['package']->id }}">
        <flux:icon.information-circle class="mt-0.5 size-5 shrink-0 text-zinc-500" />
        <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-zinc-800">
                {{ $suggestion['savings_cents'] > 0
                    ? __('The :package package would cost $:amount less', ['package' => $suggestion['package']->name, 'amount' => \App\Models\Product::dollarsLabel($suggestion['savings_cents'], withSign: false)])
                    : __('The :package package would cost the same', ['package' => $suggestion['package']->name]) }}
            </p>
            <p class="mt-1 text-sm text-zinc-600">
                {{ __('It includes :items, which you\'ve chosen. You\'d keep all your other selections.', ['items' => collect($suggestion['covered_names'])->join(', ', __(' and '))]) }}
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <flux:button size="sm" wire:click="switchToSuggestedPackage">{{ __('Switch to :package', ['package' => $suggestion['package']->name]) }}</flux:button>
                <flux:button size="sm" variant="ghost" wire:click="dismissPackageSuggestion">{{ __('Keep my choices') }}</flux:button>
            </div>
        </div>
    </div>
@endif
