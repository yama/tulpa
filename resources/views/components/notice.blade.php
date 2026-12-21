{{-- 操作の結果を伝える通知（保存したことなど）。ロールは App\View\Notice::ROLE（今の読み上げを遮らずに伝える） --}}
<p role="{{ \App\View\Notice::ROLE }}" class="alert alert-success">{{ $slot }}</p>
