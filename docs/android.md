# Prototype Android audio

Ce prototype natif Kotlin lit **une URL de flux audio autorisé** (MP3, HLS ou DASH) fournie par le serveur PHP. Il utilise Media3 `MediaSessionService` pour poursuivre la lecture lorsque l’activité est fermée ou l’écran verrouillé, afficher les commandes système et piloter un widget d’accueil.

Il ne convertit pas les pistes YouTube existantes. Les [règles développeur YouTube](https://developers.google.com/youtube/terms/developer-policies-guide) interdisent le background play du lecteur YouTube et l’isolation de sa piste audio.

## Configuration du serveur

Dans `config.php`, ajoute un jeton long et aléatoire ainsi que l’URL d’un flux que tu as le droit de diffuser :

```php
'ANDROID_PROTO_ENABLED' => '1',
'ANDROID_PROTO_TOKEN' => 'remplacer-par-un-jeton-long-aleatoire',
'ANDROID_PROTO_TITLE' => 'Mon flux autorisé',
'ANDROID_PROTO_STREAM_URL' => 'https://media.example.com/audio.mp3',
'ANDROID_PROTO_ARTWORK_URL' => '',
```

Tu peux générer un jeton avec `openssl rand -hex 32`. Utilise un jeton dédié au prototype et du HTTPS en production. L’endpoint `android_prototype.php` exige `Authorization: Bearer <jeton>`, ne se connecte pas à la base et envoie `Cache-Control: no-store`. HTTP n’est accepté que pour `127.0.0.1`, `localhost` et `10.0.2.2`, afin de tester avec l’émulateur.

## Compilation

Prérequis : JDK 17 et Android SDK 35. Depuis le dossier `android` :

```bash
./gradlew testDebugUnitTest assembleDebug
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

Le APK de debug est un prototype, pas une version de production.

## Utilisation

1. Ouvre **Jukebox Prototype**.
2. Saisis l’URL de base du serveur, par exemple `https://jukebox.example.com`, sans ajouter `android_prototype.php`.
3. Saisis le jeton puis touche **Charger**.
4. Touche **Lecture**. La notification média reste accessible pendant la lecture ; sur l’écran verrouillé, Android affiche les commandes média prises en charge par ta version et ton constructeur.
5. Ajoute le widget **Jukebox — contrôle audio** à l’écran d’accueil pour Lecture/Pause et Stop. Touche son titre pour ouvrir l’application.

Le jeton et l’URL du flux sont stockés avec `EncryptedSharedPreferences` et Android Keystore. L’application ne les journalise pas et n’autorise pas les redirections lors de l’appel API. Le service est exporté comme le recommande Media3 pour les contrôleurs système, mais seules les connexions `ControllerInfo.isTrusted()` sont acceptées. Les sauvegardes cloud et les transferts d’appareil sont exclus.

## Limites du prototype

- Une seule piste configurée ; les comptes, playlists YouTube, recherches et imports ne sont pas encore portés.
- Aucune lecture hors ligne et aucune extraction de flux YouTube.
- La lecture survit à la fermeture de l’activité, pas nécessairement à la mort du processus ou aux restrictions agressives de batterie du constructeur. Selon le téléphone, autorise l’activité en arrière-plan ou retire l’optimisation de batterie pour tester.
- Les commandes verrouillées dépendent d’Android et du lanceur. Le widget est prévu pour l’écran d’accueil, pas pour l’écran de verrouillage.
- Un test sur appareil physique reste nécessaire pour valider la lecture écran éteint, le casque/Bluetooth et le widget.
