{{-- ログアウトのボタン（ExecPlan 007 U3）。ログインしているときだけ出す。CSRF の検査を通す POST で送る --}}
@auth
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="btn btn-outline btn-sm">ログアウト</button>
    </form>
@endauth
