{{-- ログアウトのボタン（ExecPlan 007 U3）。ログインしているときだけ出す。CSRF の検査を通す POST で送る --}}
@auth
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <x-button variant="secondary">ログアウト</x-button>
    </form>
@endauth
