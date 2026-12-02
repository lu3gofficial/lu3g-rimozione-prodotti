# Changelog

## 0.8.1
- Corretto l'errore all'avvio del controllo sugli altri siti con lavori grandi (migliaia di prodotti, decine di migliaia di immagini): il server andava in errore e il pannello mostrava "Unexpected token '<' … is not valid JSON". L'elenco delle immagini da cercare ora si prepara a blocchi nei primi passi, con l'avanzamento a video, e usa molta meno memoria.
- Se il server risponde con un errore invece che con una risposta valida, il pannello lo dice in italiano con il codice; dopo l'avvio si può riprendere.

## 0.8.0
- Passo 2, nuova scelta "Destinazioni da un file": si carica un CSV o XLSX con l'indirizzo del prodotto nella colonna A e la destinazione nella colonna B (per esempio il file del consulente SEO). Ogni prodotto nel file avrà un 301 verso la sua destinazione, quelli assenti 410 (o la destinazione di riserva).
- Controlli mostrati dopo il salvataggio: prodotti non presenti nel file, righe non valide, righe che non corrispondono al lavoro, destinazioni che sono a loro volta prodotti rimossi (per quelle 410, per evitare catene verso pagine che spariscono) e destinazioni che sono brand o collezioni che resteranno senza prodotti.

## 0.7.0
- Elenco completo dei prodotti (CSV) più chiaro: colonne con nomi in italiano, esito in parole ("Da rimuovere", "Escluso", "Nel cestino", "Eliminato", "Errore") con cosa succede al prodotto, stato sul sito e "Visibile oggi", e per l'indirizzo cosa succederà ("301: rimanda alla categoria Tessuti", "410: pagina rimossa, Google la toglie dai risultati"). Le varianti sono indicate come tali; i prodotti esclusi non hanno indirizzo né immagini.
- Separatore punto e virgola (Excel in italiano apre le colonne già divise) anche per l'elenco delle immagini eliminate; nomi file come "lavoro-7-elenco-prodotti-20261202-1121.csv". Il file dei redirect resta con la virgola.

## 0.6.3
- Esiti dei controlli più chiari: per ogni sito una frase su quali immagini sono usate lì e verranno tenute, sotto il tipo di controllo, la data e cosa è stato letto.
- Quando tutti i siti sono controllati, un riepilogo dice quante immagini verranno tenute e quante si potranno eliminare.

## 0.6.2
- Con più siti controllati insieme, il riquadro si aggiorna solo quando tutti i controlli sono finiti: la fine del primo non interrompe più gli altri.

## 0.6.1
- Se un passo del controllo sta ancora finendo sul server (per esempio dopo un timeout della connessione), il pannello aspetta e continua da solo invece di fermarsi con "già in corso".

## 0.6.0
- Controllo rapido degli altri siti: legge dall'API pubblica di WordPress (senza accesso) i contenuti di ogni tipo, la libreria media, le descrizioni dei termini e i commenti, 50-100 per richiesta, e apre la home e una pagina di esempio per tipo con i fogli di stile. In prova locale con 500 articoli: 1 secondo contro 33 del controllo pagina per pagina. Se l'API è chiusa, passa da solo alle sitemap.
- Resta il controllo pagina per pagina, più lento, che vede anche i campi mostrati dai modelli del tema. Se si fanno tutti e due sullo stesso sito, un'immagine resta in uso se almeno uno dei due l'ha trovata.
- 8 letture in parallelo invece di 6.

## 0.5.1
- Il controllo pubblico degli altri siti riprende dal punto in cui si era fermato (pagina chiusa, connessione caduta, errore del server): la scheda del sito mostra quante pagine sono già state lette e i pulsanti "Riprendi il controllo" e "Ricomincia da capo". Funziona anche per i controlli avviati con la 0.5.0.
- Lo stesso controllo non può girare in due schede insieme. Più tentativi automatici sugli errori di rete.
- Togliendo un lavoro si cancellano anche i controlli lasciati a metà.

## 0.5.0
- Il controllo delle immagini sugli altri siti non usa più password: il plugin legge le pagine pubbliche di ogni sito partendo da robots.txt e dalle sitemap (Rank Math, Yoast, WordPress), apre anche i fogli di stile del sito e cerca indirizzi e nomi di file delle immagini del lavoro. Se un sito non ha sitemap segue i link interni. Sugli altri siti non serve installare niente.
- Il controllo pubblico non vede bozze, pagine private e impostazioni non pubblicate: per quei casi resta la verifica con i file.
- Tolta la verifica con password applicazione e gli endpoint REST della 0.4.0.

## 0.4.0
- Verifica diretta delle immagini sugli altri siti che usano lo stesso bucket: al passo 3 si scrivono utente e password applicazione di un amministratore dell'altro sito e il plugin fa tutto da solo (invio dell'elenco, ricerca, esito salvato nel lavoro). Utente e password non vengono salvati. Sull'altro sito serve il plugin attivo (anche senza WooCommerce). La verifica con i file CSV resta disponibile.
- La ricerca sugli altri siti copre anche i file del tema attivo e del tema padre (CSS, PHP, JS, JSON…), le descrizioni di categorie, marchi e altre tassonomie e i commenti, oltre a contenuti, campi personalizzati, opzioni e WP Offload Media.
- Per ogni sito si vede l'elenco delle immagini in uso, con il punto in cui sono state trovate.
- Passi, salvataggi, scarichi e fine dei lavori a blocchi aggiornano solo il riquadro del plugin, senza ricaricare la pagina di WordPress. Indietro e avanti del browser funzionano; se un lavoro è in corso il plugin chiede prima di cambiare passo.

## 0.3.0
- La pagina del lavoro diventa una procedura in cinque passi, una schermata per volta: Anteprima, Redirect, Immagini, Cestino, Eliminazione. Si apre da sola sul primo passo da fare.
- Ogni azione ha le sue verifiche: quelle automatiche (elenco scaricato, redirect salvati, esiti degli altri siti) si spuntano da sole, quelle da fare a mano (backup, prova su copia, controllo del sito) vanno spuntate per attivare il pulsante.
- L'eliminazione definitiva si fa solo dopo il cestino. Le domande sulle immagini sono semplificate (si eliminano? il bucket è condiviso? quali siti?).

## 0.2.2
- Corretta una regola CSS che azzerava margini e spaziature di passi, etichette ed elenchi del pannello.
- Passi del lavoro: un solo passo "adesso" alla volta. Riquadri dei numeri ridisegnati. Pulsante di scelta file in stile LU3G.

## 0.2.1
- Testata del pannello uguale a quella di LU3G Hub (logo LU3G, sfondo nero, carattere Manrope incluso nel plugin) e colori del pannello allineati allo stile LU3G.

## 0.2.0
- Bucket S3 condiviso tra più siti: export "Immagini da verificare" dal lavoro, nuova scheda "Verifica immagini" da usare sugli altri siti (cerca indirizzi e nomi di file in contenuti, campi personalizzati, opzioni, termini e WP Offload Media, senza modificare nulla) e caricamento degli esiti nel lavoro. Le immagini in uso altrove non vengono eliminate; l'eliminazione delle immagini resta bloccata finché ogni sito indicato non è verificato.
- Il plugin si attiva anche senza WooCommerce (per la sola verifica delle immagini); in quel caso il pannello richiede `manage_options`.
- Nuova grafica del pannello: testata, schede (Lavori, Verifica immagini, Guida), passi del lavoro, opzioni a scheda, caricamento file, barra di avanzamento.

## 0.1.1
- Guida "Come funziona" nel pannello (LU3G → Rimozione prodotti): cosa fare prima di iniziare, i cinque passi (elenco, anteprima, redirect, cestino, eliminazione definitiva) e cosa fare se qualcosa si interrompe. Aperta finché non c'è nessun lavoro, poi richiudibile; link dalla pagina di ogni lavoro.

## 0.1.0
- Prima versione. Pannello in LU3G → Rimozione prodotti (menu di LU3G Hub, priorità 20; senza Hub voce propria).
- Caricamento di un elenco di ID prodotto da XLSX (primo foglio) o CSV, colonna trovata da sola (intestazione "ID") o indicata a mano.
- Anteprima senza modifiche: prodotti trovati, non trovati o non prodotti, brand e collezioni che restano senza prodotti, export CSV completo.
- Redirect per ogni prodotto: 301 verso collezione, brand o categoria che restano con prodotti (per tutti o solo per gli indirizzi indicati, per esempio quelli con traffico in Search Console), 410 per gli altri. Salvati in Rank Math → Redirezioni oppure gestiti dal plugin.
- Esecuzione a blocchi con barra di avanzamento e ripresa dopo un'interruzione: cestino (annullabile, con ripristino dello stato precedente e rimozione dei redirect) o eliminazione definitiva con le funzioni di WooCommerce.
- Con l'eliminazione definitiva, eliminazione delle immagini non usate da altri contenuti; con WP Offload Media o Media Cloud i file vengono tolti anche dal bucket S3. Export dei file eliminati.
