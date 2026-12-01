@if ($targetUser ?? null)
    @if (method_exists($targetUser, 'trashed') && $targetUser->trashed())
        <span class="ms-1 small fst-italic" style="color: var(--ta-text-muted);">(Usuario eliminado)</span>
    @elseif ($targetUser->is_active === false)
        <span class="ms-1 small fst-italic" style="color: var(--ta-text-muted);">(Inactivo)</span>
    @endif
@endif
