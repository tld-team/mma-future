# UFC potpisi: uputstvo za operatora

UFC roster se preuzima lokalno. WordPress ne kontaktira `roster.watch`. Pravilo: borac koji je **sada ili je ranije bio** u UFC-u ne ulazi u MMA Future ranking — trenutni i bivši roster (`former.html`) i log promena tretiraju se isto. Isključenje je trajno. Sam uvoz dokumenta ne uklanja nikoga; to radi potvrda (administratorska ili automatska, vidi ispod).

## Redovni paket

Pre pravljenja redovnog paketa pokreni:

```bash
cd /putanja/do/mma-future/scraper
export MMAF_SCRAPER_DATA_DIR="/Users/lukamutic/Local Sites/mma-future/app/public/dev-tools/scraper/data"
.venv/bin/python -m mma_future_scraper.cli check-ufc-roster
.venv/bin/python -m mma_future_scraper.cli export-import-bundle --output output/import-ready/mmaf-import.zip
```

Uspešna provera atomski menja `data/latest/ufc_roster.json`. `data/latest/ufc_roster_status.json` pokazuje poslednji uspeh ili grešku. Ako je stranica blokirana, nepotpuna ili promeni strukturu, prethodni uspešan dokument ostaje netaknut. Redovni paket bez UFC dokumenta je validan; WordPress izveštaj navodi poslednji uspešan UFC uvoz. UFC dokument stariji od 48 sati preskače se uz upozorenje, dok se zastareo zaseban UFC paket odbija.

## Zasebna UFC provera

Kada treba proveriti samo UFC stanje:

```bash
cd /putanja/do/mma-future/scraper
export MMAF_SCRAPER_DATA_DIR="/Users/lukamutic/Local Sites/mma-future/app/public/dev-tools/scraper/data"
.venv/bin/python -m mma_future_scraper.cli check-ufc-roster
.venv/bin/python -m mma_future_scraper.cli export-ufc-roster-bundle --output output/import-ready/ufc-roster.zip
```

ZIP se otprema kroz postojeću stranicu **Regular Import**. Importer pre pisanja proverava manifest, veličinu i SHA-256 svakog dokumenta. Posle pregleda plana import treba odobriti na isti način kao redovni paket.

Pre uvoza nove verzije koda pokreni proverenu migraciju `wp mmaf system migrate`. U import pregledu proveri ciljnu bazu/sajt, identifikatore događaja, profila i UFC snimka, kao i broj novih kandidata i konflikata.

Sačuvani UFC snimak može se ponovo porediti bez mrežnog zahteva:

```bash
wp mmaf ufc status --format=json
wp mmaf ufc compare --dry-run --format=json
wp mmaf ufc compare --apply --format=json
wp mmaf background work
```

`--fighter-id=ID` sužava poređenje na jednog kanonskog borca. `--apply` vraća ID posla; `status` prikazuje njegov napredak. Admin dugme **Ponovi poređenje** radi isto.

## Automatska pravila

Sigurni slučajevi rešavaju se bez klika:

- **Potvrda sa rostera**: ime (ili poznat alias/transliteracija, ili njihova varijanta sa inicijalom/nadimkom, npr. „Chris Ewert" za „Christopher Ewert") i tačan datum rođenja se poklapaju sa trenutnim, bivšim ili log-only zapisom, bez ikakvog konflikta. Izvor potvrde je `roster_watch_auto`. Kada se pod istim imenom poklopi više naših boraca, a datum rođenja sa rostera ima tačno jedan od njih, taj jedan nema konflikt „više boraca sa istim imenom" i potvrđuje se; ostali ostaju za ručni pregled (ili se odbijaju po pravilu imenjaka).
- **Potvrda iz sopstvene istorije**: sačuvani Tapology profil borca ima završenu profesionalnu MMA borbu na UFC događaju (UFC 300, UFC Fight Night, UFC on ESPN…). Road to UFC, Contender Series i Fight Pass Invitational se ne računaju. Izvor je `career_history`, a dokaz je link na taj događaj.
- **Odbijanje imenjaka**: datumi rođenja se razlikuju dve ili više godina — to je druga osoba. Veza se pamti kao „različit borac".

Sve ostalo (samo ime bez datuma rođenja, više boraca sa istim imenom kada datum rođenja ne izdvaja jednog, razlika u polu, razlika od jedne godine) ostaje za ručni pregled. Kandidata o kojem je administrator već odlučivao ili ga je ponovo otvorio pravila više ne diraju. Svaka automatska odluka ima zapis u istoriji odluka i ispravlja se isto kao ručna.

Pravila su isključena dok ih administrator prvi put ne primeni:

```bash
wp mmaf ufc resolve                 # samo izveštaj (dry run), sa spiskom po borcu
wp mmaf ufc resolve --format=json   # pun izveštaj
wp mmaf ufc resolve --apply         # primeni i ostavi pravila uključena
wp mmaf background work
```

Matcher 3 (decembar 2026) uveo je potvrdu varijante imena i izdvajanje po datumu rođenja. Sačuvani kandidati se po novom pravilu ocenjuju pri sledećem poređenju (**Ponovi poređenje** ili `wp mmaf ufc compare --apply`); kolona *Match* pokazuje verziju matchera kojom je kandidat poslednji put upoređen.

Isto postoji na **Review → UFC Signings → Automatska UFC pravila** („Prikaži šta bi pravila sada uradila", pa „Primeni"). Kada su uključena, pozadinski posao ih pokreće posle svakog završenog poređenja i posle importa koji je doneo profil sa UFC borbom. Dok je import otvoren, pravila čekaju, jer import dozvoljava samo promene iz ranking-disposition pravila.

Javni profil razlikuje „Signed with the UFC" (trenutni roster ili vest) i „Former UFC fighter" (bivši roster ili UFC borba u istoriji); REST polje `ufc_status` vraća `current`, `former` ili `null`.

## Administratorska potvrda

1. Otvori **Review → UFC Signings**. Spisak podrazumevano prikazuje samo borce **bitne za ranking** (filter *Borci: bitni za ranking*): na trenutnom rankingu, odobrene za ranking (`is_rankable`, tu su i borci sa privremene liste) ili one koji čekaju odobrenje (privatni, normalno praćeni, priprema `ready`/`preparing`, kao pregled **Čeka odobrenje** na listi boraca). Ostali otvoreni kandidati su uglavnom imenjaci privatnih boraca koji ne mogu na listu; vide se sa *Borci: svi*. Brojač na kartici pokazuje bitne / sve otvorene, npr. `UFC Signings (45 / 2020)`. Ostali filteri sužavaju spisak po rosteru (trenutni/bivši/log), jačini poklapanja, rangiranim ili javnim borcima; više kandidata bez konflikta može se rešiti odjednom („Primeni na izabrane").
2. Uporedi MMA Future borca, roster.watch profil, datum rođenja i prikazane konflikte.
3. Uz obrazloženje izaberi **Potvrdi UFC**, **Različit borac**, **Isti borac — nedovoljan dokaz** ili **Odloži proveru**. Za potvrdu uprkos konfliktu dodaj i nezavisan URL dokaza.

Odbijena veza identiteta opstaje kroz naredne uvoze. Odluka „Isti borac — nedovoljan dokaz” ponovo se otvara samo kada se relevantan dokaz promeni. Zatvorenu odluku administrator može eksplicitno ponovo otvoriti uz obrazloženje. Promena identiteta ili dokaza između otvaranja ekrana i slanja odluke zahteva osvežavanje pregleda.

Potvrda odmah postavlja trajnu UFC oznaku, upisuje događaj i audit zapis, prazni javni keš i zakazuje pripremu novog ranking drafta. Ne aktivira novi ranking automatski: javni ranking se menja samo aktivacijom, pa borac ostaje na svom mestu do sledeće aktivacije, a njegov profil već piše „Signed with the UFC” i da napušta ranking pri sledećem ažuriranju. Novo praćenje tog borca nije moguće. Stari draft koji i dalje sadrži potvrđenog potpisnika ne može biti aktiviran; poruka i vodič na vrhu admin strana navode o kojim borcima je reč.

Kada je potpis trenutni (roster ili vest), svaki pratilac jednom dobija email i, ako ga je uključio, push da je borac potpisao za UFC i da o njegovim UFC borbama nema obaveštenja (UFC događaji nisu u kalendaru). Potvrda iz sopstvene istorije („Former UFC fighter”) ne šalje obaveštenje.

Za vest koja još nije stigla na roster.watch otvori pojedinačnog borca u **Canonical Fighters** i u odeljku **UFC signing** unesi URL dokaza, obaveznu napomenu i stvarni datum potpisa samo ako je poznat. Datum roster promene i vreme našeg otkrivanja nisu datum ugovora.

Ako je potvrda bila pogrešna, na istom mestu koristi **Correct incorrect confirmation** i upiši obavezno obrazloženje. Ispravka ostaje zabeležena u istoriji i ne vraća automatski borca u ranking ako ne ispunjava ostale uslove. Automatsko pravilo iz sopstvene istorije više ne potvrđuje borca čija je potvrda ispravljena.
