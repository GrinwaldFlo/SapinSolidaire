@php
    $timezone = config('app.local_timezone', 'Europe/Zurich');
    $localTime = fn ($date, string $format = 'd.m.Y H:i:s') => $date ? \Illuminate\Support\Carbon::parse($date)->setTimezone($timezone)->format($format) : '—';
    $statusLabels = [
        'passed' => 'Réussi',
        'failed' => 'Échoué',
        'interrupted' => 'Interrompu',
        'skipped' => 'Ignoré',
        'not_covered' => 'Non couvert',
    ];
    $duration = fn (int|float $milliseconds) => $milliseconds >= 60000
        ? sprintf('%d min %02d s', intdiv((int) $milliseconds, 60000), ((int) $milliseconds % 60000) / 1000)
        : number_format($milliseconds / 1000, 1, ',', ' ').' s';
    $allPassed = $summary['tests'] > 0 && $summary['tests'] === $summary['testsPassed'] && $summary['stepsFailed'] === 0;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rapport des tests système – Sapin Solidaire</title>
    <style>
        :root { --green: #15803d; --green-bg: #dcfce7; --red: #b91c1c; --red-bg: #fee2e2; --amber: #92400e; --amber-bg: #fef3c7; --grey: #4b5563; --grey-bg: #f3f4f6; --blue: #1e3a8a; --border: #e5e7eb; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #111827; background: #f9fafb; line-height: 1.5; }
        .page { max-width: 1200px; margin: 0 auto; padding: 2rem 1.5rem 4rem; }
        .header { background: #3b5ba9; color: #fff; padding: 2rem 1.5rem; }
        .header-inner { max-width: 1200px; margin: 0 auto; }
        .header h1 { margin: 0 0 .25rem; font-size: 1.75rem; }
        .header p { margin: 0; opacity: .9; }
        h2 { font-size: 1.35rem; margin: 2.5rem 0 1rem; color: var(--blue); border-bottom: 2px solid var(--border); padding-bottom: .4rem; }
        h3 { font-size: 1.1rem; margin: 1.5rem 0 .5rem; }
        .verdict { border-radius: .75rem; padding: 1.25rem 1.5rem; font-size: 1.15rem; font-weight: 600; margin-top: 1.5rem; }
        .verdict--passed { background: var(--green-bg); color: var(--green); }
        .verdict--failed { background: var(--red-bg); color: var(--red); }
        .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-top: 1rem; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: .75rem; padding: 1rem 1.25rem; }
        .card-value { font-size: 1.6rem; font-weight: 700; }
        .card-label { color: var(--grey); font-size: .9rem; }
        .meta { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid var(--border); border-radius: .75rem; overflow: hidden; }
        .meta th, .meta td, .table th, .table td { text-align: left; padding: .55rem .8rem; border-bottom: 1px solid var(--border); vertical-align: top; }
        .meta th { width: 16rem; color: var(--grey); font-weight: 500; }
        .table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid var(--border); font-size: .92rem; }
        .table thead th { background: var(--grey-bg); font-weight: 600; }
        .badge { display: inline-block; padding: .1rem .6rem; border-radius: 999px; font-size: .8rem; font-weight: 600; white-space: nowrap; }
        .badge--passed { background: var(--green-bg); color: var(--green); }
        .badge--failed { background: var(--red-bg); color: var(--red); }
        .badge--interrupted, .badge--skipped { background: var(--amber-bg); color: var(--amber); }
        .badge--not_covered { background: var(--grey-bg); color: var(--grey); }
        .scenario { background: #fff; border: 1px solid var(--border); border-radius: .75rem; padding: 1.25rem 1.5rem; margin-bottom: 1.5rem; }
        .scenario-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
        .scenario-head h3 { margin: 0; }
        .scenario-id { font-family: ui-monospace, monospace; color: var(--grey); }
        .muted { color: var(--grey); }
        .small { font-size: .85rem; }
        .step { border-top: 1px solid var(--border); padding: .6rem 0; }
        .step summary, .step-row { display: flex; flex-wrap: wrap; gap: .6rem; align-items: baseline; }
        .step summary { cursor: pointer; list-style: none; border-radius: .4rem; padding: .15rem .25rem; }
        .step summary::-webkit-details-marker { display: none; }
        .step summary:hover { background: #eef2ff; }
        .step-row { padding: .15rem .25rem; }
        .chevron { display: inline-block; width: 1rem; color: var(--blue); font-weight: 700; transition: transform .15s; }
        .step[open] > summary .chevron { transform: rotate(90deg); }
        .chevron--empty { visibility: hidden; }
        .chip { display: inline-flex; align-items: center; gap: .25rem; font-size: .78rem; border-radius: .3rem; padding: 0 .4rem; white-space: nowrap; }
        .chip--screenshot { background: #e0f2fe; color: #075985; }
        .chip--notes { background: var(--amber-bg); color: var(--amber); }
        .chip--error { background: var(--red-bg); color: var(--red); }
        .scenario-tools { margin: .25rem 0 .5rem; }
        .toggle-all { background: #fff; border: 1px solid var(--border); border-radius: .4rem; padding: .25rem .7rem; font-size: .85rem; color: var(--blue); cursor: pointer; }
        .toggle-all:hover { background: #eef2ff; }
        .legend { font-size: .85rem; color: var(--grey); margin: .5rem 0 0; }
        .step-number { font-family: ui-monospace, monospace; color: var(--grey); min-width: 2.5rem; }
        .step-title { flex: 1; min-width: 16rem; }
        .step-body { padding: .5rem 0 .5rem 3rem; }
        .requirement-tag { font-family: ui-monospace, monospace; font-size: .78rem; background: #eef2ff; color: var(--blue); border-radius: .3rem; padding: 0 .35rem; margin-right: .25rem; text-decoration: none; }
        .error { background: var(--red-bg); color: var(--red); border-radius: .5rem; padding: .75rem 1rem; white-space: pre-wrap; font-family: ui-monospace, monospace; font-size: .82rem; margin: .5rem 0; overflow-x: auto; }
        .notes { margin: .4rem 0; padding-left: 1.2rem; }
        .screenshot { max-width: 100%; border: 1px solid var(--border); border-radius: .5rem; margin-top: .5rem; }
        .mail-text { white-space: pre-wrap; font-family: ui-monospace, monospace; font-size: .8rem; background: var(--grey-bg); padding: .75rem; border-radius: .5rem; max-height: 24rem; overflow: auto; }
        .nowrap { white-space: nowrap; }
        .limitations li { margin-bottom: .4rem; }
        a { color: var(--blue); }
    </style>
</head>
<body>
<header class="header">
    <div class="header-inner">
        <h1>Rapport des tests système</h1>
        <p>Sapin Solidaire · généré le {{ $localTime($generatedAt) }}</p>
    </div>
</header>

<main class="page">
    <div class="verdict {{ $allPassed ? 'verdict--passed' : 'verdict--failed' }}">
        @if($allPassed)
            ✅ Tous les tests sont réussis ({{ $summary['testsPassed'] }} / {{ $summary['tests'] }}).
        @elseif($summary['tests'] === 0)
            ⚠️ Aucun résultat de test trouvé.
        @else
            ❌ {{ $summary['tests'] - $summary['testsPassed'] }} test(s) en échec sur {{ $summary['tests'] }}.
        @endif
    </div>

    <div class="cards">
        <div class="card"><div class="card-value">{{ $summary['testsPassed'] }} / {{ $summary['tests'] }}</div><div class="card-label">tests réussis</div></div>
        <div class="card"><div class="card-value">{{ $summary['scenariosPassed'] }} / {{ $summary['scenarios'] }}</div><div class="card-label">scénarios réussis</div></div>
        <div class="card"><div class="card-value">{{ $summary['steps'] - $summary['stepsFailed'] }} / {{ $summary['steps'] }}</div><div class="card-label">étapes réussies</div></div>
        <div class="card"><div class="card-value">{{ $summary['requirementsCovered'] }} / {{ $summary['requirements'] }}</div><div class="card-label">exigences couvertes ({{ $summary['requirementsFailed'] }} en échec)</div></div>
        <div class="card"><div class="card-value">{{ $mails->count() }}</div><div class="card-label">e-mails envoyés</div></div>
    </div>

    <p class="legend">Dans les scénarios, cliquez sur une étape marquée ▸ pour l'ouvrir : <span class="chip chip--screenshot">📷 Capture</span> capture d'écran de la page à la fin de l'étape, <span class="chip chip--notes">📝 Note</span> information relevée par le test (numéros attribués, temps simulé…), <span class="chip chip--error">⚠ Erreur</span> cause d'un échec.</p>

    <h2>Contexte d'exécution</h2>
    <table class="meta">
        <tr><th>Début</th><td>{{ $localTime($startedAt) }}</td></tr>
        <tr><th>Fin</th><td>{{ $localTime($finishedAt) }}</td></tr>
        @if($startedAt && $finishedAt)
            <tr><th>Durée</th><td>{{ $duration($startedAt->diffInMilliseconds($finishedAt)) }}</td></tr>
        @endif
        <tr><th>Environnement</th><td>APP_ENV={{ $environment }}</td></tr>
        <tr><th>Base de données</th><td>{{ $database }} (base de développement)</td></tr>
        <tr><th>E-mails</th><td>Écrits dans un dossier (mailer « file »), aucun envoi réel</td></tr>
        <tr><th>Navigateur</th><td>Chromium (Playwright) piloté par Pest</td></tr>
        <tr><th>Données de test</th><td>
            @if($cleaned === true)
                Supprimées en fin de passage ; paramètres et saisons d'origine restaurés.
            @elseif($cleaned === false)
                Conservées (option --keep) : lancer <code>php artisan system-test:cleanup</code>.
            @else
                Rapport régénéré : état du nettoyage inconnu.
            @endif
        </td></tr>
    </table>

    <h2>Tests</h2>
    <table class="table">
        <thead><tr><th>Test</th><th>Fichier</th><th>Durée</th><th>Résultat</th></tr></thead>
        <tbody>
        @forelse($tests as $test)
            <tr>
                <td>
                    @if($test['scenario'])
                        <a href="#{{ $test['scenario'] }}">{{ $test['label'] }}</a>
                    @else
                        {{ $test['label'] }}
                    @endif
                    @if($test['message'])
                        <div class="error">{{ \Illuminate\Support\Str::limit($test['message'], 1500) }}</div>
                    @endif
                </td>
                <td class="small muted">{{ $test['file'] }}</td>
                <td class="nowrap">{{ $duration($test['time'] * 1000) }}</td>
                <td><span class="badge badge--{{ $test['status'] }}">{{ $statusLabels[$test['status']] ?? $test['status'] }}</span></td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">Aucun résultat (fichier JUnit absent).</td></tr>
        @endforelse
        </tbody>
    </table>

    @foreach($scenarios->groupBy('group') as $group => $groupScenarios)
        <h2>{{ $group }}</h2>
        @foreach($groupScenarios as $scenario)
            <section class="scenario" id="{{ $scenario['id'] }}">
                <div class="scenario-head">
                    <span class="scenario-id">{{ $scenario['id'] }}</span>
                    <h3>{{ $scenario['title'] }}</h3>
                    <span class="badge badge--{{ $scenario['status'] }}">{{ $statusLabels[$scenario['status']] ?? $scenario['status'] }}</span>
                    <span class="muted small">{{ count($scenario['steps']) }} étape(s) · {{ $duration($scenario['duration_ms']) }}</span>
                </div>
                <p class="muted">{{ $scenario['description'] }}</p>
                @if($scenario['reason'])
                    <div class="error">{{ $scenario['reason'] }}</div>
                @endif

                <div class="scenario-tools">
                    <button type="button" class="toggle-all" data-scenario="{{ $scenario['id'] }}">Ouvrir toutes les étapes</button>
                </div>

                @foreach($scenario['steps'] as $step)
                    @php($hasDetails = $step['screenshot'] || $step['error'] || ! empty($step['notes']))
                    @if(! $hasDetails)
                        <div class="step"><div class="step-row">
                            <span class="chevron chevron--empty">▸</span>
                            <span class="step-number">{{ $step['number'] }}.</span>
                            <span class="step-title">{{ $step['title'] }}</span>
                            <span>
                                @foreach($step['requirements'] as $requirement)
                                    <a class="requirement-tag" href="#{{ $requirement }}">{{ $requirement }}</a>
                                @endforeach
                            </span>
                            <span class="muted small nowrap">{{ $duration($step['duration_ms']) }}</span>
                            <span class="badge badge--{{ $step['status'] }}">{{ $statusLabels[$step['status']] ?? $step['status'] }}</span>
                        </div></div>
                        @continue
                    @endif
                    <details class="step" data-scenario="{{ $scenario['id'] }}" @if($step['status'] === 'failed') open @endif>
                        <summary title="Cliquer pour afficher le détail de l'étape">
                            <span class="chevron">▸</span>
                            <span class="step-number">{{ $step['number'] }}.</span>
                            <span class="step-title">{{ $step['title'] }}</span>
                            <span>
                                @foreach($step['requirements'] as $requirement)
                                    <a class="requirement-tag" href="#{{ $requirement }}">{{ $requirement }}</a>
                                @endforeach
                            </span>
                            @if($step['screenshot'])
                                <span class="chip chip--screenshot">📷 Capture</span>
                            @endif
                            @if(! empty($step['notes']))
                                <span class="chip chip--notes">📝 Note</span>
                            @endif
                            @if($step['error'])
                                <span class="chip chip--error">⚠ Erreur</span>
                            @endif
                            <span class="muted small nowrap">{{ $duration($step['duration_ms']) }}</span>
                            <span class="badge badge--{{ $step['status'] }}">{{ $statusLabels[$step['status']] ?? $step['status'] }}</span>
                        </summary>
                        <div class="step-body">
                            @if($step['error'])
                                <div class="error">{{ $step['error'] }}</div>
                            @endif
                            @if(! empty($step['notes']))
                                <ul class="notes">
                                    @foreach($step['notes'] as $note)
                                        <li>{{ $note }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            @if($step['screenshot'])
                                <a href="{{ $step['screenshot'] }}" target="_blank" title="Ouvrir la capture en grand"><img class="screenshot" src="{{ $step['screenshot'] }}" alt="Capture d'écran de l'étape {{ $step['number'] }}" loading="lazy"></a>
                            @endif
                        </div>
                    </details>
                @endforeach
            </section>
        @endforeach
    @endforeach

    <h2>Couverture des exigences</h2>
    <p class="muted">Exigences de <code>{{ \App\SystemTests\Report\SystemTestReport::REQUIREMENTS_FILE }}</code> et étapes de test qui les vérifient.</p>
    @foreach($requirements as $section => $sectionRequirements)
        <h3>{{ $section }}</h3>
        <table class="table">
            <thead><tr><th>Exigence</th><th>Description</th><th>Vérifiée par</th><th>Statut</th></tr></thead>
            <tbody>
            @foreach($sectionRequirements as $requirement)
                <tr id="{{ $requirement['id'] }}">
                    <td class="nowrap"><strong>{{ $requirement['id'] }}</strong></td>
                    <td>{{ $requirement['text'] }}</td>
                    <td class="small">
                        @forelse($requirement['steps'] as $step)
                            <div><a href="#{{ $step['scenario'] }}">{{ $step['scenario'] }}</a> étape {{ $step['number'] }} – {{ $step['title'] }}</div>
                        @empty
                            <span class="muted">—</span>
                        @endforelse
                    </td>
                    <td><span class="badge badge--{{ $requirement['status'] }}">{{ $statusLabels[$requirement['status']] }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endforeach

    <h2>E-mails envoyés pendant les tests</h2>
    <table class="table">
        <thead><tr><th>Heure</th><th>Destinataire</th><th>Objet et contenu</th></tr></thead>
        <tbody>
        @forelse($mails as $mail)
            <tr>
                <td class="nowrap">{{ $mail['sent_at']?->format('H:i:s') }}</td>
                <td class="small">{{ $mail['to'] }}</td>
                <td>
                    <details>
                        <summary>{{ $mail['subject'] }}</summary>
                        <div class="mail-text">{{ $mail['text'] }}</div>
                        <a class="small" href="{{ $mail['eml'] }}">Message complet (.eml)</a>
                    </details>
                </td>
            </tr>
        @empty
            <tr><td colspan="3" class="muted">Aucun e-mail.</td></tr>
        @endforelse
        </tbody>
    </table>

    <h2>Limites connues des tests</h2>
    <ul class="limitations">
        <li>Les tests tournent sur la base de développement locale ; les saisons actives ou futures y sont temporairement décalées de 100 ans pendant le passage, puis restaurées.</li>
        <li>Le transfert HTTP du justificatif (envoi multipart) n'est pas exercé : le serveur intégré de Pest ne transmet pas les fichiers. Le fichier est déposé dans le stockage temporaire de Livewire puis remis au composant comme après un envoi réel (validation, enregistrement et accès restent testés).</li>
        <li>L'application est servie par le processus de test (serveur intégré de Pest) : la session et l'utilisateur connecté sont reconstruits à chaque requête pour que chaque onglet (famille, administrateur, accueil) ait sa propre session, comme sur un vrai serveur.</li>
        <li>Les e-mails sont envoyés par la file d'attente (file dédiée aux tests) puis écrits dans un dossier : le transport SMTP et la copie IMAP ne sont pas testés.</li>
        <li>Les compteurs anonymes de suivi des inscriptions de la saison de test sont supprimés avec elle.</li>
    </ul>
</main>
<script>
    // "Open all steps" / "Close all steps" button of each scenario
    document.querySelectorAll('.toggle-all').forEach((button) => {
        button.addEventListener('click', () => {
            const steps = document.querySelectorAll(`details.step[data-scenario="${button.dataset.scenario}"]`);
            const open = Array.from(steps).some((step) => ! step.open);
            steps.forEach((step) => { step.open = open; });
            button.textContent = open ? 'Fermer toutes les étapes' : 'Ouvrir toutes les étapes';
        });
    });
</script>
</body>
</html>
