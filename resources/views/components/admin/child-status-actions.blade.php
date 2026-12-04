@props(['child', 'canChangeStatus'])

{{-- Status badge of a child, followed by the admin status action available for it. --}}
<span class="inline-edit">
    <span class="{{ $child->status_badge_class }}">{{ $child->status_label }}</span>
    @if($canChangeStatus)
        @if($child->status === \App\Models\Child::STATUS_REJECTED)
            <x-admin.child-status-reset-button :childId="$child->id" />
        @elseif($child->previousDistributionStatus())
            <x-admin.child-status-revert-button :child="$child" />
        @endif
    @endif
</span>
