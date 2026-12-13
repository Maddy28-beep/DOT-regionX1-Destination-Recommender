{{-- What DOT can still do with an account it has already decided on: take access away, or look at a rejected one again. $e the account. --}}
<span class="cell-muted">{{ $e->review_note }}</span>
@if ($e->status === 'approved')
    <form method="POST" action="{{ route('admin.establishments.reject', $e) }}" onsubmit="return confirm('Remove access? This partner is signed out and cannot sign in again until you approve them. The listing stays as it is.');" style="margin-top:6px;">
        @csrf
        <button type="submit" class="btn btn-outline btn-xs">Remove access</button>
    </form>
@else
    <form method="POST" action="{{ route('admin.establishments.reconsider', $e) }}" style="margin-top:6px;">
        @csrf
        <button type="submit" class="btn btn-outline btn-xs">Review again</button>
    </form>
@endif
