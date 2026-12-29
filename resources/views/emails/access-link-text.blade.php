Bonjour,

{!! $introText !!}

Utilisez le lien ci-dessous pour {{ $linkAction }} :
{!! $accessUrl !!}

Ce lien est valable pendant {{ \App\Models\EmailToken::VALIDITY_DAYS }} jours.

{!! $closingText !!}

{!! $footerText !!}
