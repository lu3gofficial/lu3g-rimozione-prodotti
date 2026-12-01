# Changelog

## 0.1.1
- Guida "Come funziona" nel pannello (LU3G → Rimozione prodotti): cosa fare prima di iniziare, i cinque passi (elenco, anteprima, redirect, cestino, eliminazione definitiva) e cosa fare se qualcosa si interrompe. Aperta finché non c'è nessun lavoro, poi richiudibile; link dalla pagina di ogni lavoro.

## 0.1.0
- Prima versione. Pannello in LU3G → Rimozione prodotti (menu di LU3G Hub, priorità 20; senza Hub voce propria).
- Caricamento di un elenco di ID prodotto da XLSX (primo foglio) o CSV, colonna trovata da sola (intestazione "ID") o indicata a mano.
- Anteprima senza modifiche: prodotti trovati, non trovati o non prodotti, brand e collezioni che restano senza prodotti, export CSV completo.
- Redirect per ogni prodotto: 301 verso collezione, brand o categoria che restano con prodotti (per tutti o solo per gli indirizzi indicati, per esempio quelli con traffico in Search Console), 410 per gli altri. Salvati in Rank Math → Redirezioni oppure gestiti dal plugin.
- Esecuzione a blocchi con barra di avanzamento e ripresa dopo un'interruzione: cestino (annullabile, con ripristino dello stato precedente e rimozione dei redirect) o eliminazione definitiva con le funzioni di WooCommerce.
- Con l'eliminazione definitiva, eliminazione delle immagini non usate da altri contenuti; con WP Offload Media o Media Cloud i file vengono tolti anche dal bucket S3. Export dei file eliminati.
