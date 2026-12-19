# Tailwind の走査の範囲の外のフィクスチャ（Markdown）

resources/css/app.css の走査の範囲（source(none) と @source）の外にあるので、次のクラスは生成物に現れてはならない。
tests/Feature/FrontendBuildTest.php が確かめる。ほかのファイルでこのクラスを使わない。

<div class="bg-[#a1b2c3]"></div>
