# Propušteni događaji i borci koji „fale"

Svaki borac na sajt stiže kroz **redovni scrape kartona događaja**. Ako karton nekog događaja nikad nije skinut, njegovi učesnici ili ne postoje na sajtu ili postoje samo kao protivnik iz nečije karijere (bez pola, kategorije, datuma rođenja — „Stored profile unavailable"). Spisak važnih boraca koji je klijent ranije poslao (Priorities/CSV) služi samo kao **kontrola** da li redovni put radi; nije izvor za scrape.

## Zašto je nastala rupa (decembar 2026)

Lokalno stanje scrapera (`data/state/events_index.json`) počinje od 12. 9. 2026. Planer listinga je preskakao nepoznate događaje starije od najstarijeg poznatog (`before_coverage_start`), pa period od početka formule (9. 5. 2026) do 11. 9. 2026 nikad nije sistematski prođen.

Od decembra 2026 planer nepoznat događaj sa datumom od početka perioda uvek tretira kao posao (`period_backfill`); `before_coverage_start` važi samo pre 9. 5. 2026. Kad se listing namerno prolazi duboko, uvek dodaj `--known-events-file`, inače se ponovo skidaju i događaji koje sajt već ima iz ranijih uvoza. Događaji iz tog perioda na sajtu postoje samo ako ih je doneo raniji uvoz ili ako se pominju u karijeri nekog borca. Primeri: PFL New York (31. 7.) i Super RIZIN 5 (10. 9.) — zato su Usman Nurmagomedov i Razhabali Shaydullaev stigli samo kroz probni CSV.

## Gde se vidi

- **System Check → Pokrivenost događaja**: broj događaja u periodu poznatih samo iz karijera, poslednjih 30, i preuzimanja:
  - *Spisak za scraper* — URL-ovi događaja bez skinutog kartona (karijerni + oni koje sačuvani profili pominju, a sajt ih nema);
  - *Događaji koje sajt već ima* — za dopunu listinga;
  - *Pun izveštaj (JSON)* — sa kontrolnom listom klijentovih imena (pun profil / samo protivnik / nije na sajtu);
  - *Red za osvežavanje* — kandidati čiji je profil stariji od 20 dana (vidi ispod).
- WP-CLI: `wp mmaf operations coverage-gaps [--format=table|json|urls|known] [--from=YYYY-MM-DD] [--career-only]`.
- System Check red `period_events_without_scraped_card` je upozorenje dok broj nije 0.

UFC kartoni, Road to UFC i Contender Series se ne računaju (namerno se ne skidaju).

## Dopuna, korak 1: ciljano (brzo)

1. System Check → *Spisak za scraper* → sačuvaj kao `output/safe-scrape/coverage-gaps.txt` (velike promocije mogu ići prve).
2. System Check → *Događaji koje sajt već ima* → sačuvaj kao `app/public/dev-tools/scraper/data/state/wordpress_known_events.txt`.
3. Dvoklik na `output/safe-scrape/run-events-gaps.command` (`safe_scrape.py gaps`): tura od najviše 20 događaja, pauza 10 s, čeka do 10 min na ručno rešenu Cloudflare proveru. Ispisuje „skinuto X od Y, preostalo Z"; sledeća tura je ponovno pokretanje. Događaj koji ne uspe dva puta se preskače i ispiše kao „ODUSTATO". `--preview` samo prebrojava.
4. Kad je preostalo 0: `prepare_fighters.py`, skidanje profila, paket, import.

Direktno preko CLI-ja: `run --results-only --force-recheck-event-file <spisak>` (URL-ovi ili `tapology_event_…`, jedan po liniji, `#` je komentar).

Ako web preuzimanje spiska istekne, isto daje `wp mmaf operations coverage-gaps --format=urls` (odnosno `--format=known`).

### Karton događaja koji sajt zna iz karijere (od v2.28.1)

Događaj i borbu koje je sajt upisao iz karijere borca kasnije dopunjuje karton istog događaja. Import ih smatra istim zapisom:

- **Događaj:** isti Tapology ID i isti datum. Naziv i adresa mogu da se razlikuju, jer Tapology kasnije dopiše podnaslov.
- **Borba:** isti Tapology ID, isti događaj i ista dva borca.

Tada se ostale borbe sa kartona upisuju normalno. Ako se razlikuje datum ili učesnik borbe, karton ostaje na pregledu kao pravi sukob.

Do v2.28.0 je ovo bio sukob identiteta, pa je ceo karton ostajao neupisan. Uvoz #19 tako nije upisao 149 od 185 dopunjenih događaja i 741 borbu. Izveštaj uvoza sada posebno prikazuje „Not written to the site", odvojeno od napomena za pregled.

## Dopuna, korak 2: ceo period kroz listing (temeljno)

Ciljani spisak ne može da nađe događaj u kojem nijedan naš borac sa profilom nije učestvovao. Za to se jednom prođe listing do početka perioda, a događaji koje sajt već ima se preskaču:

```bash
output/safe-scrape/run-events-planned-batch.command --backfill --max-pages 120
```

`safe_scrape.py events` uvek dodaje `--known-events-file`, ako `data/state/wordpress_known_events.txt` postoji; `--backfill` dodaje `--plan-include-backfill --plan-lookback-days 220`. Plan pre skidanja prikazuje koliko je posla (`known_in_wordpress` su preskočeni). Tempo i Cloudflare: isto kao za ostale nadgledane runove.

## Priprema kandidata

Borac sa sačuvanim profilom dobija učitanu karijeru (borbe, poslednja borba, pokrivenost) odmah posle importa, i dok je još privatan. Objava i ulazak u ranking i dalje idu kroz **Approve & prepare**. Lista boraca ima pregled **Čeka odobrenje**.

Kandidati sačuvani pre ove promene: dugme **Učitaj karijere kandidata** na Fighters stranici, ili `wp mmaf data-process enqueue-candidates` (izveštaj) / `--apply`.

## Profili koje ranking duguje (red za osvežavanje)

Od Formule v2.1 provera karijere ne zastareva: ako borac nije imao novu borbu, na Tapology-ju se ništa nije promenilo i profil ostaje važeći. Nova borba stiže redovnim scrape-om događaja, a sa njom i borčev profil.

**System Check → Red za osvežavanje** (ili `wp mmaf data-process refresh-queue > source_enrichment_queue.json`) daje samo borce kojima novo skidanje nešto menja:

1. **prolaze pravila** po podacima koje sajt ima: normalno praćen, nije UFC, nije preko 34 godine kad su godine poznate, najviše 30 borbi, u granici poraza za broj pobeda, bar jedna pobeda ili poraz, borba od početka perioda (9. 5. 2026);
2. **i** sajt nema sačuvan profil (`profile_missing`, link iz izvora borca), **ili** sačuvani profil nema dokaz cele karijere (stari parser, `career_evidence_missing`), **ili** sajt zna za borbu noviju od profila (`new_fight_after_profile`).

Za **svakog** borca, bez obzira na razlog (`profile_missing`, `career_evidence_missing`, `new_fight_after_profile`), važi još i prag **neto pobeda** (pobede − porazi), podrazumevano **≥ 3**. Izuzetak je borac koji je **sada na rankingu**: on uvek ostaje u redu, jer od profila zavisi njegovo mesto. Odluka od 13. 12. 2026: na rankingu #61 za top 500 treba neto ≥ 3, a nijedan borac sa neto ≤ 2 nije iznad 625. mesta; svako skidanje profila je ~18 s nadgledanog rada, a i ručni pregled takvih boraca je trošak bez koristi. Na stagingu red pada sa 2.511 na ~55 stavki.

Koji rekord se broji:

- rekord koji je Tapology naveo u sačuvanom profilu (`record_source: source_record`);
- bez njega, za borca **bez sačuvanog profila**: rekord koji Tapology navodi na borčevoj **poslednjoj borbi** (`prefight_*`) plus ishod te borbe; isti rekord još jednom proverava granicu poraza i 30 borbi. Uzima se samo rekord sa poslednje borbe i samo ako je dokazan (`record_evidence_json`); rekord sa starije borbe je zastareo (`record_source: bout_recorded_record`);
- inače rezultati koje sajt ima (`record_source: site_results`).

Stavka nosi `net_wins` i `record_source`, a dokument `min_net_wins`. `--min-net-wins=off` isključuje prag za sve.

```bash
wp mmaf data-process refresh-queue > source_enrichment_queue.json                    # prag 3
wp mmaf data-process refresh-queue --min-net-wins=5 > source_enrichment_queue.json   # stroži prag
wp mmaf data-process refresh-queue --min-net-wins=off > source_enrichment_queue.json # bez praga
```

Profil čija je cela istorija učitana, a Tapology-jev zbir (W-L-D-NC) se ne slaže sa njegovim spiskom borbi, ne ulazi: ista stranica daje isti odgovor, to rešava čovek (ili nova borba). Profil čija istorija nije do kraja učitana ulazi ponovo.

Borci bez DoB-a ulaze, ali posle onih sa poznatim godinama: dokaz karijere i pol im trebaju svakako, a DoB stiže uz profil kad ga Tapology ima (inače ostaje ručni unos, pregled **Fali samo DoB**). Redosled: rangirani, čekaju odobrenje, odobreni, ostali; unutar grupe prvo imena sa klijentove kontrolne liste (samo redosled), pa poznate godine, pa poeni iz aktivnog obračuna, pa neto pobede (više prvo). Borci bez profila nemaju poene, pa njih redom određuju neto pobede.

Pre skidanja pravila otpisuju sve što ionako ne može na listu. Rekord iz profila pročitanog pre dokaza o rekordu (stari parser) važi za isključenje (porazi, više od 30 borbi): borac se privremeno pauzira i vraća se na proveru kad dobije novu borbu. Provera iz decembra 2026: od 73 takve presude, 71 je ostala ista posle novog profila.

Borci čija je poslednja borba pre početka perioda ne ulaze (odluka iz novembra 2026, potvrđena 8. 12. 2026): dobijaju profil tek kad imaju novu borbu kroz redovni scrape.

### Rutina uz redovni run

Ovaj red je **jedini izvor zaostalih profila**. Scraper (`build-fighter-profile-queue --queue-mode strict-daily`) sam dodaje nikad skinutog borca samo ako se borio na događaju iz ovog ciklusa (`changes.json`). Borci sa starijih (npr. dopunjenih) događaja ne ulaze sami; pre ove promene ~1.300 takvih boraca iz 185 dopunjenih događaja vraćalo se u red u svakom ciklusu.

1. Posle skidanja događaja: System Check → *Red za osvežavanje* → sačuvaj kao `app/public/dev-tools/scraper/data/latest/source_enrichment_queue.json`.
2. Odluke o praćenju: `wp mmaf fighter tracking-export --output=…/data/latest/tracking_decisions.json` (vidi `docs/FIGHTER_TRACKING_WORKFLOW.md`). Tako redovni red preskače i borce sa događaja iz ovog ciklusa koje su pravila već pauzirala ili isključila (`opponent_only`, `paused` bez nove borbe).
3. `prepare_fighters.py`: prvo novi borci iz događaja, pa ovaj spisak. Profili koje je scraper lokalno skinuo u poslednjih 20 dana (još neuvezeni) se preskaču. `--enrichment-limit N` ograničava koliko ulazi u jedan run.
4. `run-fighters.command`, paket, import. Import sam ponovo priprema borce; ručno ostaju draft, odobravanje i aktivacija.

### Ponovno čitanje sačuvanih profila (jednokratno, bez skidanja)

Do decembra 2026 parser je pogrešno čitao deo istorija, pa se Tapology-jev zbir (W-L-D-NC) „nije slagao" sa spiskom borbi. Zbir je bio tačan. Greške su bile sledeće:

- sakrivene kartice drugih sportova su ostavljale karijeru „nedokazanom";
- „Modified Rules MMA" meč se brojao kao pro MMA;
- nerešeno ili NC sa „vs." u nazivu događaja čitalo se kao predstojeća borba;
- kartica sa sumnjivom granicom je odbacivana;
- redovi bez oznake pro/amater nisu prihvatani ni kad se tačno slažu sa „Pro MMA Record".

Parser revizija 2 (`parser_revision: 2`) ovo ispravlja. Već skinuti profili se ponovo čitaju iz sačuvanih snimaka stranica:

```bash
python -m mma_future_scraper.cli reread-stored-profiles            # samo izveštaj
python -m mma_future_scraper.cli reread-stored-profiles --apply    # prepravlja data/latest/fighter_profiles.json, uz rezervnu kopiju
```

Vreme skidanja ostaje isto. Sajt prihvata isto vreme sa drugačijim sadržajem samo kad je revizija veća od sačuvane. Posle toga ide redovan paket i import. Uradi to **pre** izvoza reda za osvežavanje.

- Profil pročitan revizijom 1 ponovo ulazi u red, osim ako lokalno već ima dokaz.
- Profil bez sačuvanog snimka ulazi u red (`career_evidence_missing`).
- Neslaganje koje ostane posle revizije 2 rešava čovek.

### Pravila pre ručnog rada

Pre nego što se od admina traži DoB, proveravaju se sva pravila koja mogu da isključe borca.

- **Rekord još nije potvrđen.** Proveravaju se porazi i više od 30 borbi po rekordu koji je Tapology naveo. Takvo isključenje je privremeno (pauza).
- **Nema sačuvanog profila.** Koristi se rekord koji Tapology navodi na poslednjoj borbi, plus ishod te borbe. Tako se borac preko granice poraza ili preko 30 borbi pauzira bez skidanja profila. Kao i dosad, vraća se na proveru kad dobije novu borbu, a tada odlučuje rekord sa te borbe (pravilo `ranking-disposition-v6`).
- **Poslednja borba nije potvrđena.** Neaktivnost se računa po najnovijoj borbi poznatoj sajtu ili sačuvanom profilu.
- **Fali samo DoB.** U ovom pregledu na Fighters listi su samo borci kojima bi DoB otvorio put do liste. Poređani su po poenima.
- **Drugi sportovi se ne gledaju.** Mečevi u boksu, kickboxingu, muay thaiju i drugim sportovima ne traže odluku admina i ne koče borca; računa se samo profesionalni MMA rekord. Stari pregled se jednom sam zatvara posle deploy-a (v2.28.0): ko je čekao odluku nastavlja normalno, a ko je uklonjen samo zbog drugih sportova vraća se u praćenje, osim ako ga isključuje neko drugo pravilo.

Primena na postojeće borce, svaki put prvo izveštaj pa potvrda:

```bash
wp mmaf fighter ranking_disposition --all          # izveštaj za sve borce, ništa ne menja
wp mmaf fighter ranking_disposition --apply --all
wp mmaf fighter other-sports-release               # šta je ostalo od starog pregleda drugih sportova
wp mmaf fighter other-sports-release --apply       # završi odmah (inače ga radnik završi sam)
```

Poseban scraper red `build-ranking-refresh-queue` (osvežavanje na 20–30 dana) od v2.1 nije potreban.

### `prepare_fighters.py` i odluke o praćenju (lokalni wrapper)

`output/safe-scrape/prepare_fighters.py` je van repozitorijuma. Scraperov `build_fighter_profile_queue` već prima `tracking_decisions_path`, ali ga wrapper još ne prosleđuje. Predlog izmene (ručno, u lokalnom fajlu):

```diff
     parser.add_argument(
         "--enrichment-limit",
         ...
     )
+    parser.add_argument(
+        "--tracking-decisions",
+        type=Path,
+        default=None,
+        help="Izvoz `wp mmaf fighter tracking-export`; default: data/latest/tracking_decisions.json ako postoji.",
+    )
     args = parser.parse_args(argv)
 ...
+    tracking = args.tracking_decisions or (LATEST_DIR / "tracking_decisions.json")
     queue, report, _ = build_fighter_profile_queue(
         include_run_history=True, queue_mode="strict-daily", latest_changes_path=scope_path,
+        tracking_decisions_path=tracking if tracking.exists() else None,
     )
```

Ručno pokretanje: `python prepare_fighters.py --tracking-decisions /putanja/tracking_decisions.json`. Ako dokument ne postoji, red se pravi kao i dosad, samo bez filtera praćenja.

## Lista boraca

- „Profil nije skidan — poznat samo kao protivnik iz tuđe karijere": borac postoji samo kao protivnik; po dogovoru od 22. 11. takvi se ne skidaju, osim ako dođu kroz karton događaja iz perioda.
- „Karijera još nije učitana iz sačuvanog profila": provere ispod (missing last fight, record mismatch…) su posledica, ne uzrok.
