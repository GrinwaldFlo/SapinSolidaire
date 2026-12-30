@php
    use App\Models\Child;
    use App\Models\Role;
    use Illuminate\Support\Str;

    // French punctuation never starts or ends a line alone
    $french = fn (string $text) => preg_replace(['/ (?=[:;?!»])/u', '/(?<=«) /u'], "\u{00A0}", $text);
    $markdown = fn (string $text) => new \Illuminate\Support\HtmlString(Str::markdown($french($text), ['html_input' => 'escape']));
    $actors = [
        'admin' => 'Administrateur',
        'family' => 'Famille',
        'validator' => 'Validateur',
        'organizer' => 'Organisateur',
        'reception' => 'Accueil',
    ];
    $roleLabels = [
        Role::ADMIN => 'Administrateur',
        Role::VALIDATOR => 'Validateur',
        Role::FAMILY_VALIDATOR => 'Validateur de familles',
        Role::ORGANIZER => 'Organisateur',
        Role::RECEPTION => 'Accueil',
    ];
    $statusLabels = Child::statusLabels();
    $path = [
        Child::STATUS_PENDING => 'La demande est envoyée.',
        Child::STATUS_VALIDATED => 'Le cadeau est accepté.',
        Child::STATUS_PRINTED => 'La carte existe, le code est attribué.',
        Child::STATUS_RECEIVED => 'Le cadeau est arrivé.',
        Child::STATUS_GIVEN => 'La famille a son cadeau.',
    ];
    $exits = [
        Child::STATUS_REJECTED => 'Une correction est attendue de la famille. Après sa modification, le cadeau est de nouveau à valider.',
        Child::STATUS_REJECTED_FINAL => 'Le cadeau ne sera pas offert. La famille ne peut plus le modifier.',
    ];
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Guide de Sapin Solidaire</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #1b2438; --soft: #56607a; --line: #dde2ec; --paper: #ffffff; --ground: #f4f6fa;
            --brand: #3b5ba9; --brand-dark: #263f7c; --mark: #e11d48;
            --admin: #4b5563; --family: #b45309; --validator: #6d28d9; --organizer: #0f766e; --reception: #1d4ed8;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; scroll-padding-top: 1.5rem; }
        body { margin: 0; font: 1rem/1.6 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--ground); }
        a { color: var(--brand-dark); }
        h1, h2, h3 { line-height: 1.25; text-wrap: balance; }
        code { font-size: .92em; background: var(--ground); padding: .1em .35em; border-radius: .25em; }

        .banner { background: var(--brand); color: #fff; padding: 3rem 1.5rem; }
        .banner-inner, .layout { max-width: 86rem; margin: 0 auto; }
        .banner h1 { margin: 0 0 .5rem; font-size: 2.25rem; }
        .banner p { margin: 0; max-width: 44rem; font-size: 1.1rem; }

        .layout { display: grid; grid-template-columns: 16rem minmax(0, 1fr); gap: 3rem; padding: 2rem 1.5rem 5rem; }
        .toc { position: sticky; top: 1.5rem; align-self: start; max-height: calc(100vh - 3rem); overflow-y: auto; }
        .toc-title { margin: 0 0 .5rem; font-weight: 700; }
        .toc-list { list-style: none; margin: 0; padding: 0; }
        .toc-link { display: block; padding: .4rem .75rem; border-left: 3px solid var(--line); color: var(--ink); text-decoration: none; }
        .toc-link:hover, .toc-link:focus-visible { border-color: var(--brand); background: var(--paper); }
        .toc-actor { display: block; font-size: .82rem; }

        .section { margin-bottom: 4rem; }
        .section > h2 { margin: 0 0 .75rem; font-size: 1.7rem; }
        .lead { max-width: 46rem; color: var(--soft); }
        .lead p { margin: 0 0 .75rem; }

        .actor--admin { color: var(--admin); } .actor--family { color: var(--family); } .actor--validator { color: var(--validator); }
        .actor--organizer { color: var(--organizer); } .actor--reception { color: var(--reception); }
        .chapter-actor { margin: 0; font-weight: 600; }

        .path { list-style: none; margin: 1.5rem 0; padding: 0; display: grid; grid-template-columns: repeat(5, 1fr); gap: 1.5rem; }
        .path-item { position: relative; background: var(--paper); border: 1px solid var(--line); border-radius: .6rem; padding: 1rem; }
        .path-item:not(:last-child)::after { content: "→"; position: absolute; right: -1.25rem; top: 50%; transform: translateY(-50%); color: var(--soft); }
        .path-status { display: block; font-weight: 700; }
        .path-text { font-size: .92rem; color: var(--soft); }
        .exits { max-width: 46rem; }
        .exits dt { font-weight: 700; }
        .exits dd { margin: 0 0 .75rem; color: var(--soft); }

        .step { display: grid; grid-template-columns: minmax(16rem, 22rem) minmax(0, 1fr); gap: 2rem; align-items: start; padding: 2rem 0; border-top: 1px solid var(--line); }
        .step h3 { margin: 0 0 .5rem; font-size: 1.2rem; }
        .step-number { color: var(--soft); font-variant-numeric: tabular-nums; margin-right: .35rem; }
        .step-text p { margin: 0 0 .75rem; }
        .step-info { position: sticky; top: 1.5rem; }
        .marks { list-style: none; margin: 1rem 0 0; padding: 0; counter-reset: mark; }
        .marks li { counter-increment: mark; position: relative; padding: 0 0 .6rem 2.25rem; font-size: .95rem; }
        .marks li::before { content: counter(mark); position: absolute; left: 0; top: .05rem; width: 1.5rem; height: 1.5rem; border-radius: 50%; background: var(--mark); color: #fff; font-size: .85rem; font-weight: 700; line-height: 1.5rem; text-align: center; }

        .shot { margin: 0; }
        .shot-button { display: block; width: 100%; padding: 0; border: 1px solid var(--line); border-radius: .5rem; background: var(--paper); overflow: hidden; cursor: zoom-in; }
        .shot-button:focus-visible { outline: 3px solid var(--brand); outline-offset: 3px; }
        .shot-image { display: block; width: 100%; height: auto; }
        .shot--phone .shot-button { max-width: 23rem; margin: 0 auto; border: .5rem solid var(--ink); border-radius: 1.75rem; }
        .shot--mail .shot-button { max-width: 36rem; margin: 0 auto; }
        .shot--document .shot-button { max-width: 34rem; margin: 0 auto; }
        .shot-caption { max-width: 36rem; margin: 0 auto .5rem; font-size: .92rem; color: var(--soft); }

        .table-scroll { overflow-x: auto; }
        .access { border-collapse: collapse; background: var(--paper); border: 1px solid var(--line); }
        .access th, .access td { padding: .5rem .9rem; border-bottom: 1px solid var(--line); text-align: center; }
        .access th:first-child { text-align: left; }
        .access tbody th { font-weight: 500; }
        .access-yes { color: #15803d; font-weight: 700; }
        .access-no { color: var(--soft); }
        .credits { color: var(--soft); font-size: .92rem; max-width: 46rem; }

        .viewer { width: 96vw; max-width: none; height: 94vh; max-height: none; padding: 0; border: 0; border-radius: .5rem; background: var(--paper); }
        .viewer::backdrop { background: rgb(15 23 42 / .8); }
        .viewer-bar { position: sticky; top: 0; z-index: 1; display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .6rem 1rem; background: var(--paper); border-bottom: 1px solid var(--line); }
        .viewer-title { font-weight: 600; }
        .viewer-close { font: inherit; padding: .35rem 1rem; border: 1px solid var(--line); border-radius: .4rem; background: var(--paper); cursor: pointer; }
        .viewer-image { display: block; max-width: 100%; margin: 0 auto; }

        @media (max-width: 64rem) {
            .layout { grid-template-columns: minmax(0, 1fr); gap: 2rem; }
            .toc { position: static; max-height: none; }
            .step { grid-template-columns: minmax(0, 1fr); gap: 1rem; }
            .step-info { position: static; }
            .path { grid-template-columns: minmax(0, 1fr); }
            .path-item:not(:last-child)::after { content: "↓"; right: auto; left: 50%; top: auto; bottom: -1.6rem; transform: none; }
        }
        @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } }
        @media print {
            body { background: #fff; }
            .banner { color: var(--ink); background: none; padding: 0 0 1rem; }
            .layout { display: block; padding: 0; }
            .toc, .viewer { display: none; }
            .section { break-before: page; }
            .step { break-inside: avoid; grid-template-columns: 15rem minmax(0, 1fr); }
            .step-info { position: static; }
            .shot-image { max-height: 22cm; width: auto; max-width: 100%; margin: 0 auto; }
        }
    </style>
</head>
<body>
<header class="banner">
    <div class="banner-inner">
        <h1>Guide de Sapin Solidaire</h1>
        <p>Une saison complète, de la préparation du site à la remise des cadeaux. Chaque étape montre l'écran réel et explique ce qu'il faut y faire.</p>
    </div>
</header>

<div class="layout">
    <nav class="toc" aria-label="Sommaire">
        <p class="toc-title">Sommaire</p>
        <ul class="toc-list">
            <li><a class="toc-link" href="#parcours">Le parcours d'un cadeau</a></li>
            @foreach($chapters as $chapter)
                <li>
                    <a class="toc-link" href="#chapitre-{{ $chapter['number'] }}">
                        {{ $chapter['number'] }}. {{ $chapter['title'] }}
                        <span class="toc-actor actor--{{ $chapter['actor'] }}">{{ $actors[$chapter['actor']] }}</span>
                    </a>
                </li>
            @endforeach
            <li><a class="toc-link" href="#roles">Qui a accès à quoi</a></li>
        </ul>
    </nav>

    <main>
        <section class="section" id="parcours">
            <h2>Le parcours d'un cadeau</h2>
            <div class="lead"><p>Le statut de chaque enfant indique où en est son cadeau. Il avance dans cet ordre :</p></div>
            <ol class="path">
                @foreach($path as $status => $text)
                    <li class="path-item">
                        <span class="path-status">{{ $statusLabels[$status] }}</span>
                        <span class="path-text">{{ $text }}</span>
                    </li>
                @endforeach
            </ol>
            <div class="lead"><p>Pendant la validation, deux autres statuts sont possibles :</p></div>
            <dl class="exits">
                @foreach($exits as $status => $text)
                    <dt>{{ $statusLabels[$status] }}</dt>
                    <dd>{{ $text }}</dd>
                @endforeach
            </dl>
        </section>

        @foreach($chapters as $chapter)
            <section class="section" id="chapitre-{{ $chapter['number'] }}">
                <p class="chapter-actor actor--{{ $chapter['actor'] }}">{{ $actors[$chapter['actor']] }}</p>
                <h2>{{ $chapter['number'] }}. {{ $chapter['title'] }}</h2>
                <div class="lead">{{ $markdown($chapter['text']) }}</div>

                @foreach($chapter['steps'] as $step)
                    <article class="step" id="etape-{{ $chapter['number'] }}-{{ $step['number'] }}">
                        <div class="step-info">
                            <h3><span class="step-number">{{ $chapter['number'] }}.{{ $step['number'] }}</span>{{ $french($step['title']) }}</h3>
                            <div class="step-text">{{ $markdown($step['text']) }}</div>
                            @if($step['marks'])
                                <ol class="marks">
                                    @foreach($step['marks'] as $mark)
                                        <li>{{ $french($mark) }}</li>
                                    @endforeach
                                </ol>
                            @endif
                        </div>
                        @if($step['image'])
                            <figure class="shot shot--{{ $step['kind'] }}">
                                @if($step['subject'])
                                    <figcaption class="shot-caption">Objet : <strong>{{ $step['subject'] }}</strong></figcaption>
                                @endif
                                <button type="button" class="shot-button" data-title="{{ $chapter['number'] }}.{{ $step['number'] }} {{ $step['title'] }}" aria-label="Agrandir l'image : {{ $step['title'] }}">
                                    <img class="shot-image" src="{{ $step['image'] }}" alt="Écran : {{ $step['title'] }}" loading="lazy">
                                </button>
                            </figure>
                        @endif
                    </article>
                @endforeach
            </section>
        @endforeach

        <section class="section" id="roles">
            <h2>Qui a accès à quoi</h2>
            <div class="lead"><p>Une personne peut avoir plusieurs rôles : elle voit alors les pages de chacun.</p></div>
            <div class="table-scroll">
                <table class="access">
                    <thead>
                        <tr>
                            <th scope="col">Page</th>
                            @foreach($roles as $role)
                                <th scope="col">{{ $roleLabels[$role] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pages as $page)
                            <tr>
                                <th scope="row">{{ $page['label'] }}</th>
                                @foreach($roles as $role)
                                    @if(in_array($role, $page['roles'], true))
                                        <td class="access-yes">Oui</td>
                                    @else
                                        <td class="access-no">–</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <p class="credits">Guide généré le {{ \App\Support\LocalTime::format($generatedAt, 'd.m.Y') }} à partir du site lui-même. Les familles, les enfants et les adresses e-mail sont fictifs, et les réglages sont des exemples.</p>
    </main>
</div>

<dialog class="viewer" id="viewer" aria-labelledby="viewer-title">
    <div class="viewer-bar">
        <span class="viewer-title" id="viewer-title"></span>
        <button type="button" class="viewer-close" id="viewer-close">Fermer</button>
    </div>
    <img class="viewer-image" id="viewer-image" alt="">
</dialog>

<script>
    // Enlarged screenshot: closed with the button, the Escape key or a click outside
    const viewer = document.getElementById('viewer');
    const viewerImage = document.getElementById('viewer-image');

    document.querySelectorAll('.shot-button').forEach((button) => {
        button.addEventListener('click', () => {
            const image = button.querySelector('img');
            viewerImage.src = image.src;
            viewerImage.alt = image.alt;
            document.getElementById('viewer-title').textContent = button.dataset.title;
            viewer.showModal();
            viewer.scrollTop = 0;
        });
    });
    document.getElementById('viewer-close').addEventListener('click', () => viewer.close());
    viewer.addEventListener('click', (event) => { if (event.target === viewer) viewer.close(); });

    // Print every picture, even those not loaded yet
    window.addEventListener('beforeprint', () => document.querySelectorAll('img[loading]').forEach((image) => { image.loading = 'eager'; }));
</script>
</body>
</html>
