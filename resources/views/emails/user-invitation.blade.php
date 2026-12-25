<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $siteName }}</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            line-height: 1.6;
            color: #333;
            max-width: 600px;
            margin: 0 auto;
            padding: 20px;
        }
        .header {
            background-color: #2d5a27;
            color: white;
            padding: 20px;
            text-align: center;
            border-radius: 8px 8px 0 0;
        }
        .content {
            background-color: #f9f9f9;
            padding: 30px;
            border-radius: 0 0 8px 8px;
        }
        .button {
            display: inline-block;
            background-color: #2d5a27;
            color: white;
            padding: 15px 30px;
            text-decoration: none;
            border-radius: 5px;
            margin: 20px 0;
        }
        .footer {
            text-align: center;
            margin-top: 20px;
            color: #666;
            font-size: 0.9em;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>🎄 {{ $siteName }}</h1>
    </div>
    <div class="content">
        <p>Bonjour,</p>

        <p>{{ $adminName }} vous invite à rejoindre l'équipe de {{ $siteName }}.</p>

        <p>Cliquez sur le bouton ci-dessous pour choisir votre mot de passe et créer votre compte :</p>

        <p><a href="{{ $invitationUrl }}" class="button">Créer mon compte</a></p>

        <p><strong>Ce lien est personnel, valable {{ $validityDays }} jours et utilisable une seule fois.</strong></p>

        <p>Si vous n'attendiez pas cette invitation, ignorez cet e-mail.</p>
    </div>
</body>
</html>
