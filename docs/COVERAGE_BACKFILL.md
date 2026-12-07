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

```bash
cd "/Users/lukamutic/Local Sites/mma-future"
export MMAF_SCRAPER_DATA_DIR="$PWD/app/public/dev-tools/scraper/data"
split -l 20 coverage-gaps-*.txt output/safe-scrape/gaps-   # po 20 događaja
scraper/.venv/bin/python -u -m mma_future_scraper.cli run --results-only --headed --browser-channel chrome \
  --force-recheck-event-file output/safe-scrape/gaps-aa
```

`--force-recheck-event-file` prima URL-ove ili `tapology_event_…` ID-jeve, jedan po liniji (`#` je komentar) ili JSON listu. Događaji se otvaraju direktno, bez listinga. Zatim uobičajeno: `prepare_fighters.py` (učesnici ulaze u redovni red boraca), skidanje profila i import.

## Dopuna, korak 2: ceo period kroz listing (temeljno)

Ciljani spisak ne može da nađe događaj u kojem nijedan naš borac sa profilom nije učestvovao. Za to se jednom prođe listing do početka perioda, a događaji koje sajt već ima se preskaču:

```bash
scraper/.venv/bin/python -u -m mma_future_scraper.cli run --results-only --headed --browser-channel chrome \
  --plan-listing --plan-include-backfill --plan-lookback-days 220 --plan-max-pages 120 \
  --known-events-file known-events-*.txt
```

Plan pre skidanja prikazuje koliko je posla (`known_in_wordpress` su preskočeni). Tempo i Cloudflare: isto kao za ostale nadgledane runove (pauze 4–7 s, prekid i nastavak preko checkpointa).

## Priprema kandidata

Borac sa sačuvanim profilom dobija učitanu karijeru (borbe, poslednja borba, pokrivenost) odmah posle importa, i dok je još privatan. Objava i ulazak u ranking i dalje idu kroz **Approve & prepare**. Lista boraca ima pregled **Čeka odobrenje**.

Kandidati sačuvani pre ove promene: dugme **Učitaj karijere kandidata** na Fighters stranici, ili `wp mmaf data-process enqueue-candidates` (izveštaj) / `--apply`.

## Zastareli profili kandidata

Provera karijere traži profil mlađi od 30 dana. Ranking refresh red pokriva samo borce koji su već na rang listi, pa kandidat bez rang pozicije može da ostane zaglavljen. **System Check → Red za osvežavanje** (ili `wp mmaf data-process refresh-queue > source_enrichment_queue.json`) daje `mmaf_source_enrichment_v1` spisak kandidata čiji je profil stariji od 20 dana, koji su se borili od početka perioda i nisu isključeni pravilima. Fajl se stavlja u `data/latest/source_enrichment_queue.json`; `prepare_fighters.py` ga sam spaja sa redovnim redom.

## Lista boraca

- „Profil nije skidan — poznat samo kao protivnik iz tuđe karijere": borac postoji samo kao protivnik; po dogovoru od 22. 11. takvi se ne skidaju, osim ako dođu kroz karton događaja iz perioda.
- „Karijera još nije učitana iz sačuvanog profila": provere ispod (missing last fight, record mismatch…) su posledica, ne uzrok.
- „profil stariji od 30 dana": u redu za osvežavanje.
