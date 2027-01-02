

# wish list des features


## features

- [ ] version "appli" du site "pwa" pour mobile
- [x] import playlist spotify
- [ ] notification (réseau social) d'un compte à l'autre (suivre une playlist publique)
- [ ] interface d'import spotify (match par entré, status importation), sauvegarde en db
- [ ] download des YT -> conversion MP3 sur l'appli, mise en cache.
   - peut être dans un client lourd ? / un container ?
   - 

- [x] CSS ascii art (hacker)
- [x] pillotage au clavier sur le web, comme interface terminal
- [x] settings utilisateurs stoqué en base (dark mode, css/styling, mode terminal ? ...)

- [ ] lecture background



## stack,dette tech

- [x] gestion des migration database
- [x] créatiuon de compte bloqué  (mode privé), uniquement par admin)
- [x] interface web "admin" pour créer comptes utilisateurs
- [x] seed database de l'admin
- [ ] admin tool dump database

# storage
s3 coté downloader, URL de storage stoqué dans le backend. 

# gui

- une gui pour marquer quel playlist on download / quel morceaux dans une playlist. ( on veut peut être pas toute la playlist. )
    - jq doit représenter ce flag
    - le downloader doit download les trucs flagés poru download. 

une GUI (desktop) pour jb cli et le downloader. (rust, go ?, python tk  )
