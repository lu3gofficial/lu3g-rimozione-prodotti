# LU3G Rimozione Prodotti

Plugin WordPress per togliere in blocco migliaia di prodotti WooCommerce da un elenco di ID, limitando i danni SEO.
Pensato per cataloghi grandi (migliaia di prodotti fuori produzione), utilizzabile su qualsiasi sito WooCommerce.

**Versione:** 0.8.1 (02/12/2026). Controllo degli altri siti corretto per i lavori con migliaia di prodotti. 0.8.0: Redirect con destinazioni da un file (es. del consulente SEO). 0.7.0: Elenco prodotti in CSV più chiaro (colonne in italiano, punto e virgola per Excel). 0.6.3: Esiti dei controlli più chiari, con riepilogo finale. 0.6.2: Due controlli insieme non si interrompono più. 0.6.1: Il controllo aspetta da solo il passo precedente invece di fermarsi. 0.6.0: Controllo rapido degli altri siti dall'API pubblica di WordPress (50-100 contenuti per richiesta), oltre al controllo pagina per pagina; se si fanno tutti e due, un'immagine resta se almeno uno la trova. 0.5.1: Il controllo degli altri siti riprende da dove si era fermato. 0.5.0: Controllo delle immagini sugli altri siti del bucket leggendo le loro pagine pubbliche (sitemap e fogli di stile), senza password e senza installare nulla sugli altri siti. 0.4.0: ricerca anche in file del tema, descrizioni e commenti (verifica con i file); passi e salvataggi senza ricaricare la pagina. 0.3.0: Procedura guidata in cinque passi con verifiche prima di ogni azione (l'eliminazione definitiva solo dopo il cestino). 0.2.2: Correzioni all'interfaccia. 0.2.1: Testata come LU3G Hub. 0.2.0: Verifica delle immagini sugli altri siti che usano lo stesso bucket S3 e nuova grafica del pannello.
Provata su un WordPress di prova con WooCommerce simulato:
**va provata su una copia del sito vero prima di usarla in produzione.**

## Come si usa

Pannello: **LU3G → Rimozione prodotti** (menu di LU3G Hub; senza Hub, voce "LU3G Rimozione Prodotti") (serve il permesso `manage_woocommerce`; sui siti senza WooCommerce, usati solo per la verifica delle immagini, `manage_options`).
Schede: **Lavori**, **Verifica immagini**, **Guida**.

1. **Carica il file** (.xlsx o .csv). La colonna degli ID si trova da sola se l'intestazione è "ID"; altrimenti indica la lettera.
   Caricare il file non modifica niente.
2. **Anteprima** (parte da sola, a blocchi): per ogni ID dice se esiste ed è un prodotto e legge indirizzo, SKU, brand,
   collezione, categoria principale e immagini. Il riepilogo mostra i **brand e le collezioni che resterebbero senza prodotti**.
3. **Scarica l'elenco completo (CSV)**: è il backup dei dati e degli indirizzi, che dopo l'eliminazione non si recuperano.
4. **Impostazioni dei redirect**:
   - *301 solo per gli indirizzi elencati, 410 per gli altri* (predefinito, consigliato): incolla gli indirizzi con traffico o
     link esterni (per esempio dall'export Pagine di Search Console);
   - *301 per tutti* verso la pagina più vicina;
   - *410 per tutti*.
   La pagina più vicina è la collezione se resta con prodotti, altrimenti il brand, altrimenti la categoria, altrimenti la
   destinazione di riserva (se vuota: 410). I redirect si salvano in **Rank Math → Redirezioni** (se il modulo è attivo) oppure li
   gestisce il plugin.
5. **Esecuzione** (scrivendo CESTINO o ELIMINA per conferma), a blocchi con barra di avanzamento:
   - per ogni prodotto prima si salva il redirect; se non si salva, il prodotto **non** viene toccato;
   - **Cestino**: reversibile. "Annulla" rimette i prodotti com'erano (stesso stato, stesso indirizzo) e toglie i redirect creati;
   - **Elimina definitivamente**: con le funzioni di WooCommerce (pulisce meta, termini, tabelle di ricerca, varianti).
     Si può fare anche dopo il cestino, cambiando l'impostazione.
   Se la pagina si chiude, si riprende dal punto in cui si era fermata.

Alla fine: ricalcolo dei contatori dei termini e svuotamento della cache prodotti di WooCommerce.

## Immagini (anche su S3)

Con l'eliminazione definitiva e l'opzione attiva, il plugin elimina le immagini del prodotto (in evidenza, galleria, varianti)
**solo se nessun altro contenuto le usa** (immagine in evidenza di qualsiasi contenuto o galleria di un altro prodotto, anche nel
cestino). Un'immagine condivisa tra più prodotti dell'elenco si elimina con l'ultimo di loro.

Le immagini restano allegati di WordPress anche quando i file sono su S3: si eliminano con `wp_delete_attachment()` e il plugin
di offload (WP Offload Media, Media Cloud, …) toglie il file anche dal bucket. Il pannello dice se ha riconosciuto un plugin di
offload. Se non lo riconosce, i file potrebbero restare nel bucket: "Scarica immagini eliminate (CSV)" dà l'elenco dei file.

### Bucket condiviso con altri siti

Se lo stesso bucket serve più siti, un'immagine di questo sito può essere usata anche da un altro (sito clonato, immagine
incollata per indirizzo in una pagina, …): eliminandola, sparirebbe anche là. Con un plugin di offload riconosciuto il lavoro parte
con "bucket condiviso" e **l'eliminazione delle immagini resta bloccata** finché ogni sito indicato non è stato verificato:

1. nel lavoro, riquadro *Immagini sul bucket condiviso*: indica gli altri siti e scarica **Immagini da verificare (CSV)**
   (ID allegato, indirizzo, chiave nel bucket);
2. su ogni altro sito, con questo plugin installato da LU3G Hub (lì WooCommerce non serve): **Verifica immagini** → carica il file.
   Solo letture, a blocchi: cerca indirizzi e nomi di file in `posts` (contenuti, guid), `postmeta` (Elementor, JetEngine, ACF,
   gallerie, metadati degli allegati), `termmeta`, `options` (transient esclusi) e nella tabella `as3cf_items` di WP Offload Media.
   Il confronto toglie misure (`-300x300`), `-scaled`, `-rotated` e la doppia estensione `.webp`; vale la chiave completa ma anche
   solo il nome del file (nel dubbio si tiene). Scarica **l'esito (CSV)**;
3. nel lavoro, **Carica esiti** (anche più file insieme). Le immagini "in uso" non vengono eliminate e il motivo finisce nella
   colonna "messaggio". Se un esito non copre tutte le immagini del lavoro, il blocco resta.

Se il bucket è usato solo da questo sito, basta sceglierlo nel riquadro.

Filtro per escludere immagini (per esempio usate in pagine Elementor):
```php
add_filter( 'lu3g_rp_delete_attachment', function ( $delete, $attachment_id ) { return $delete; }, 10, 2 );
```

## Da sapere

- I brand e le collezioni che restano vuoti **non vengono modificati**: vanno tolti a mano da menu e pagine che li collegano.
- I redirect gestiti dal plugin rispondono solo dove WordPress darebbe 404. Per il 410 viene disattivata l'ipotesi automatica di
  WordPress, che altrimenti reindirizza a un prodotto con nome simile (prodotto-1 → prodotto-13).
- Rank Math: i redirect si inseriscono nella sua tabella nello stesso formato del pannello (confronto "Esatto", percorso senza
  dominio). Dopo la prova su copia, controllare in Rank Math → Redirezioni che uno di questi risponda come atteso.
- Ricerca: FiboSearch e simili si aggiornano con gli hook di eliminazione; se l'indice resta vecchio, ricostruirlo dal loro pannello.
- Hook a fine lavoro: `do_action( 'lu3g_rp_job_finished', $job_id, $mode )`.
- Disinstallazione: toglie il registro dei lavori; la tabella dei redirect del plugin resta (altrimenti tornerebbero 404),
  a meno di `define( 'LU3G_RP_UNINSTALL_DATA', true );` in wp-config.php.

## Aggiornamenti e rilascio

Il plugin si aggiorna dalle release di GitHub (`lu3gofficial/lu3g-rimozione-prodotti`), come gli altri plugin LU3G: compare in
LU3G Hub e gli aggiornamenti arrivano anche in Bacheca.
1. Aumenta la versione in `lu3g-rimozione-prodotti.php` (`Version:` e `LU3G_RP_VERSION`) e `Stable tag` in `readme.txt`.
2. Aggiungi la sezione in `CHANGELOG.md` (diventa la nota della release).
3. Commit, poi `git tag vX.Y.Z && git push && git push --tags`, oppure su GitHub Actions → Release → Run workflow.

`includes/class-updater.php` è generato da lu3g-updater (file `.lu3g-updater`): non modificarlo a mano.
