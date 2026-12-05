@php
  $openGraph = $openGraph ?? \App\Helpers\Helpers::openGraph();
@endphp
<meta property="og:image" content="{{ $openGraph['image'] }}" />
<meta property="og:image:secure_url" content="{{ $openGraph['image'] }}" />
<meta property="og:image:width" content="{{ $openGraph['image_width'] }}" />
<meta property="og:image:height" content="{{ $openGraph['image_height'] }}" />
<meta property="og:image:alt" content="{{ $openGraph['image_alt'] }}" />
<meta name="twitter:card" content="summary_large_image" />
<meta name="twitter:image" content="{{ $openGraph['image'] }}" />
<meta name="twitter:image:alt" content="{{ $openGraph['image_alt'] }}" />
