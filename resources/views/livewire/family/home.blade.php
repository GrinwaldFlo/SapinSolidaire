<div>
    @if(!$emailSent)
        {{-- Snowfall overlay --}}
        <div class="snowfall pointer-events-none fixed inset-0 z-50 overflow-hidden" aria-hidden="true">
            @for ($i = 0; $i < 40; $i++)
                <div class="snowflake"
                     style="
                        left: {{ rand(0, 100) }}%;
                        animation-delay: {{ rand(0, 80) / 10 }}s;
                        animation-duration: {{ rand(100, 240) / 10 }}s;
                        opacity: {{ rand(4, 10) / 10 }};
                        font-size: {{ rand(10, 24) }}px;
                     "
                >&#10052;</div>
            @endfor
        </div>

        <style>
            .snowflake {
                position: fixed;
                top: -30px;
                color: white;
                text-shadow: 0 0 3px rgba(255,255,255,0.7);
                animation-name: snowfall, snowsway;
                animation-timing-function: linear, ease-in-out;
                animation-iteration-count: infinite, infinite;
            }

            @keyframes snowfall {
                0%   { top: -5%; }
                100% { top: 105%; }
            }

            @keyframes snowsway {
                0%, 100% { transform: translateX(0); }
                25%      { transform: translateX(15px); }
                75%      { transform: translateX(-15px); }
            }
        </style>
    @endif

    @if($seasonStatus === 'active')
        <div class="card">
            @if(!$emailSent)
                <div class="text-center mb-8">
                    <span class="text-6xl mb-4 block">🎁</span>
                    <h2 class="section-title">Demande de cadeau</h2>

                    @if($registrationClosedMessage)
                        <div class="notice-warning notice-spaced text-left">
                            <p class="notice-title">Inscriptions closes</p>
                            <p class="notice-text">@linkify($registrationClosedMessage)</p>
                        </div>
                    @elseif($introductionText)
                        <div class="intro-text text-multiline">@linkify($introductionText)</div>
                    @endif
                </div>

                @if($canRequestAccessLink)
                    <form wire:submit="sendLink" class="space-y-6">
                        <div>
                            <label for="email" class="field-label !mb-2">
                                {{ $registrationClosedMessage ? 'Vous avez déjà fait une demande ? Entrez votre adresse e-mail pour la consulter' : 'Votre adresse e-mail' }}
                            </label>
                            <input
                                type="email"
                                id="email"
                                wire:model="email"
                                class="field-input"
                                placeholder="exemple@email.com"
                                required
                            >
                            @error('email')
                                <p class="field-error mt-2">{{ $message }}</p>
                            @enderror
                        </div>

                        <button
                            type="submit"
                            class="btn-primary"
                            wire:loading.attr="disabled"
                            wire:loading.class="opacity-50 cursor-not-allowed"
                        >
                            <span wire:loading.remove>Recevoir le lien d'accès</span>
                            <span wire:loading>Envoi en cours...</span>
                        </button>
                    </form>
                @endif
            @else
                <div class="page-stack">
                    <div class="text-center">
                        <span class="text-6xl mb-4 block">✉️</span>
                        <h2 class="text-2xl font-bold text-green-600 dark:text-green-400 mb-4">E-mail envoyé !</h2>
                        <p class="text-muted mb-4">
                            Un e-mail avec le lien d'accès a été envoyé à <strong>{{ $email }}</strong>.
                        </p>
                        <p class="text-muted">
                            Cliquez sur le lien reçu pour continuer votre demande. Le lien est valable pendant {{ \App\Models\EmailToken::VALIDITY_DAYS }} jours. Si vous redemandez un lien, vous recevez le même lien, valable {{ \App\Models\EmailToken::VALIDITY_DAYS }} jours à partir de la nouvelle demande.
                        </p>
                    </div>

                    <div class="notice-warning text-left">
                        <p class="notice-title">Vous ne recevez pas l'e-mail ?</p>
                        <ul class="notice-list">
                            <li>Vérifiez votre dossier <strong>spam</strong> (courrier indésirable).</li>
                            <li>Vérifiez que votre boîte de réception n'est pas pleine : l'e-mail ne peut pas être reçu s'il n'y a plus assez d'espace.</li>
                            <li>Vérifiez que l'adresse <strong>{{ $email }}</strong> est correcte.</li>
                        </ul>
                    </div>

                    @if($season?->responsible_email)
                        <div class="notice-info text-left">
                            <p>
                                En cas de problème, vous pouvez nous contacter à l'adresse
                                <a href="mailto:{{ $season->responsible_email }}" class="link">{{ $season->responsible_email }}</a>.
                            </p>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    @elseif($seasonStatus === 'future')
        <div class="card text-center">
            <span class="text-6xl mb-4 block">📅</span>
            <h2 class="section-title">Bientôt disponible</h2>
            <p class="text-muted text-multiline">@linkify($statusMessage)</p>
        </div>
    @else
        <div class="card text-center">
            <span class="text-6xl mb-4 block">🎄</span>
            <h2 class="section-title">À bientôt !</h2>
            <p class="text-muted text-multiline">@linkify($statusMessage)</p>
        </div>
    @endif

    @if($season)
        <div class="card mt-6">
            <h2 class="section-title">
                <span>📅</span> Agenda
            </h2>

            <div class="space-y-4">
                <div class="agenda-item">
                    <span class="text-green-500 text-lg mt-0.5">🟢</span>
                    <div>
                        <p class="detail-value">Ouverture des inscriptions</p>
                        <p class="text-muted">{{ $season->start_date->format('d/m/Y') }}</p>
                    </div>
                </div>

                @if($season->modification_deadline)
                    <div class="agenda-item">
                        <span class="text-orange-500 text-lg mt-0.5">⏰</span>
                        <div>
                            <p class="detail-value">Clôture des inscriptions</p>
                            <p class="text-muted">{{ $season->modification_deadline->format('d/m/Y') }}</p>
                        </div>
                    </div>
                @endif

                @if($pickupSlots->isNotEmpty())
                    <div class="pt-2">
                        <div class="agenda-item mb-3">
                            <span class="text-lg mt-0.5">🎁</span>
                            <div>
                                <p class="detail-value">Créneaux de récupération des cadeaux</p>
                                <p class="field-help text-multiline">@linkify($pickupSlotsInfo)</p>
                            </div>
                        </div>

                        <div class="ml-8 space-y-2">
                            @foreach($pickupSlots as $slot)
                                <div class="slot-pill">
                                    <span>📦</span>
                                    <span>
                                        {{ \App\Support\FrenchDate::format($slot->start_datetime, 'l d/m/Y') }}
                                        de {{ $slot->start_datetime->format('H\hi') }}
                                        à {{ $slot->end_datetime->format('H\hi') }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>
