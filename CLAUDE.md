# Online Basketball Coach (plugin `online-basketball-coach`)

WordPress-plugin achter onlinebasketballcoach.nl: een remake van die site voor **zelfstandige coaches**, gebouwd op de
modules van TC Manager (TC Portaal). Elke coach heeft een eigen omgeving (opleidingsplan, vaardigheden, oefeningen
met tekentool, trainingen, playbooks, wiki, planbord). De sitebeheerder beheert de **centrale oefeningenbank** en de
centrale vaardigheden; coaches krijgen kopieën die de bank volgen zolang ze die niet zelf aanpassen. Abonnementen via
Mollie. Eigenaar: Luit (INCITE). Clubcoaches gebruiken TC Portaal (repository `tc-manager`).

Communiceer in het **Nederlands**. Code-commentaar Engels; teksten in de app Nederlands, met Engelse vertalingen.

## Werken met twee Claude-accounts

- Eerst `git pull`, dan een eigen branch per taak; klaar → tests/browsercontrole, push, pull request.
- Release (versie, zip) alleen op `main` na het mergen. Niet tegelijk aan `assets/app/app.js` werken.
- Beslissingen die het andere account moet weten: in dit bestand of in de pull request.

## Verschillen met TC Portaal (belangrijk bij overnemen)

| | TC Portaal | Online Basketball Coach |
|---|---|---|
| Namespace / prefix | `TCM`, `tcm-`, `tcm_` | `OBC`, `obc-`, `obc_` |
| Tekstdomein | `'tc-manager'` (JS: `__('tekst')`) | `'online-basketball-coach'`, óók in de JS: `__('tekst', 'online-basketball-coach')` |
| Gebruikers | TC + trainers van een club | zelfstandige coaches, sitebeheerder (`ExerciseService::site_admin`) |
| Inhoud | Nederlands | Nederlandse bron + Engelse laag: `ContentI18n` (`data/i18n/content-en.json.gz`, sleutels = Nederlandse titels/teksten) |
| Vaardigheden | bibliotheek per club | centrale bank → kopieën per coach (`CentralBank::copy_to`, `central_id`/`central_hash`) |
| Tests | PHPUnit | geen testsuite: controleer met PHP-lint en in de browser |
| Inloggen | wp-login.php | eigen loginpagina in de app (`?obc_auth=…`); voor Playwright cookies via `tools/browser.sh` |

Dingen die alleen in TC Portaal horen (niet overnemen): demovereniging, menu per rol, TC-rollen, vergaderingen,
teamindeling, Moneybird.

**Video's** (sinds 1.2.0) is de videowall van TC Portaal, aangepast voor coaches: `includes/Domain/Videos/VideoService.php`.
Zichtbaarheid `mine` (alleen de coach) of `all` (alle coaches); video's uit de centrale omgeving zijn altijd voor
iedereen. De sitebeheerder ("redactie") licht uit en mag alles bewerken. Een video bewaart de namen van zijn
vaardigheden en de codes van zijn leeftijden, zodat andere coaches ze in hun eigen bibliotheek terugzien. Reacties
staan in de omgeving van de video. Wijzigingen aan de videowall in TC Portaal dus met de hand overnemen.

## Afspraken

- **Termen (woordenboek)**: Dish-pass (niet dump-off pass), finishen / de finish (niet afwerken / afwerking),
  man-meer-situatie, transitie, 3-tegen-2, het screen. `includes/Domain/Plans/Terms.php`; het woordenboek staat in de
  TC-repo (`startpakket/oefeningen-maken/basketbalwoordenboek.json`). Engelse teksten: "drill" voor oefening, "skill",
  "learning pathway" voor leerlijn, "learning goal" voor leerdoel.
- **Nieuwe teksten** altijd vertalen (en_US en en_GB): `languages/*.po` + `.mo` en de JS-json
  `languages/online-basketball-coach-<locale>-<md5 van assets/app/app.js>.json`. Hulpmiddel in de TC-repo:
  `python3 tools/port-to-obc/missing_strings.py <deze repo>`, dan `en.json` invullen en `--apply en.json`.
- **Migraties**: eigen nummering (`Migrator::VERSION`, nu 36). Een migratie uit TC Portaal schrijf je hier opnieuw met
  het volgende nummer. Let bij het wijzigen van teksten op `origin_hash`/`central_hash` (zie `v23_terms`), anders
  lijkt een kopie "door de coach aangepast" en volgt hij de bank niet meer.
- **Claude in de plugin** (pdf lezen, tekeningen herkennen, vertalen): sleutel in wp-admin onder Basketball Coach
  (`obc_anthropic_key`). Op een Nederlandse site worden Engelse pdf-oefeningen vertaald; op een Engelse site schrijft
  Claude in het Engels.

## Testen

```bash
tools/setup-test-env.sh                       # eenmalig: MariaDB, PHP, WordPress op :8081, plugin actief, centrale bank
OBC_LANG=en_US tools/setup-test-env.sh        # zelfde, Engelse site (gebruik dan een nieuwe database/OBC_WORK)
tools/browser.sh tools/examples/screenshot.py vaardigheden scherm.png 5
for f in $(git ls-files '*.php'); do php -l $f | grep -v '^No syntax'; done; node --check assets/app/app.js
```

Test als sitebeheerder (centrale bank) én als coach: maak een coach met `wp_create_user` en
`ClubService::create_workspace`, en zet `OBC_USER=<login>` voor `tools/browser.sh`.

## Release

```bash
python3 tools/release.py 1.2.0 nl.txt en.txt     # één changelogregel per regel, NL en EN in dezelfde volgorde
```

Maakt de commit, tag `v1.2.0`, en in `dist/` de zip en een patch. Versies in deze repo: v1.0.0 (start), v1.1.0, v1.2.0 (video's), v1.2.1, v1.2.2, v1.3.0 (gelijk met TC 0.72.1), v1.4.0 (deels gelijk met TC 1.17.1: oefenkaart, small sided games, video-transcript, navigatie), v1.5.0 (leerlijn 4.2, Leerlijnen-schermen, Leerlijn beheren voor de redactie, 538 startpakket-oefeningen), v1.6.0 (seizoensplanning per team: rollen, spelmomenten, kaarten, voorbeeldtraining, blokevaluatie, overdracht), v1.6.1 (één schrijfwijze per tag, auteur INCITE), v1.6.2 (startpakket met Als-dan-regels, tijdelijke knop Oefeningen resetten), v1.6.3 (die knop haalt alle oefeningen uit de centrale bank).

## Gelijktrekken met TC Portaal

- **Laatst gelijkgetrokken**: TC Portaal `v1.17.1` → OBC `1.4.0`, `1.5.0` en `1.6.0` (release 1 van 3, met
  `port_js.py --only` en met de hand): Claude-model `claude-sonnet-5-5` en fouten in gewone taal (`DiagramVision::api_message`),
  meer vaste termen (migratie v27), vaste tag Small sided game + knop Alleen spelvormen (v28), periode bij Toegevoegd,
  oefenkaart met QR-code (`card`, v29, `ExerciseCards` zonder voorbeeldtrainingen: de drie vormen komen uit oefeningen bij
  hetzelfde leerdoel), `printPage()`/`printLogo()` (logo: werkruimte, site of `logo-print.svg`), oefening openen via
  `#/oefeningen/<id>`, video-transcript en -samenvatting met zoeken (v30), navigatie terug (`NAV`/`navOrigin`/`useBackState`)
  en `lockScroll`/`ownScroll`.
  Release 2 → OBC `1.5.0`: leerlijn 4.2 "één lijst" (`data/leerlijn/leerlijn.json`, zelfde formaat als TC;
  `Leerlijn::bundled()`/`install_bundled()`/`adopt_bundled()`, migratie v31), Leerlijn beheren in de app voor de redactie
  (`LeerlijnEditor`, `SkillEditor`, routes `/leerlijn/beheer…`, `CFG.lrnAdmin`, route `#/leerlijnbeheer`; zonder
  voorstellen, correcties, seizoensplanning, voordrachten, zip-import en Opnieuw beginnen), de Leerlijnen-schermen van
  TC (alle weergaven, leerdoelscherm met oefeningen per fase, opent bij de leeftijd van je team; `lrnHash` i.p.v.
  sessionStorage), en de 538 startpakket-oefeningen in de centrale bank (`data/exercises/startpakket.json.gz`,
  `StartpakketImport`, knop Startpakket-oefeningen in Oefeningen; `Exchange` met `own_only`). **Tijdelijk, om te testen** (dec. 2026, gaat er later weer uit): knop Oefeningen resetten in dat scherm (`DELETE exercises/startpakket`, `StartpakketImport::reset`) haalt alle oefeningen uit de centrale bank (sinds 1.6.3; in 1.6.2 alleen die van het startpakket), in stukken van 100. wp-admin → Leerlijn toont
  alleen nog de stand en de indeling van oefeningen. Niet overgenomen: koppelingen van video's en plays aan de leerlijn
  (OBC-video's en plays hebben geen `lrn_skills`).
  Release 3 → OBC `1.6.0`: seizoensplanning per team zoals in TC (migratie v32: `role` in `season_goals`, tabellen
  `season_evals` en `season_handovers`): rol per leerdoel per blok (Accent/Doorlopend/Herhaling, `SpRole` op het planbord,
  doorlopend in latere blokken via `SeasonPlanService::carried()`), vier spelmomenten (`Leerlijn\Moments`), wedstrijdkaart
  (`MatchCardPrint`) en coachkaart (`Leerlijn\CoachCard`, `data/leerlijn/coachkaart.json`, tabblad Coachkaart in Leerlijn
  beheren), voorbeeldtraining op zaaltijd (`Plans\ExampleTraining`, met de centrale bank), blokevaluatie (`SpEval`; de
  coach zet zelf een leerdoel als Herhaling in het volgende blok: `POST season-plan/team/{id}/herhaling`) en overdracht
  (`Leerlijn\Pillars`, `HandoverPrint`). Leerdoelkaarten `LrnGoalLinks`/`GcSkill` van TC (zonder accent per blok).
  Niet overgenomen (alleen voor clubs): runbook, eigen vaardigheden en accenten, TC-overzicht van de blokevaluaties,
  modules, licentiecheck.
  Daarna TC `v1.17.2` → OBC `1.6.1`: één schrijfwijze per tag, `ExerciseService::TAG_SAME` in `tags_in()` (alleen
  op een Nederlandse site, `ContentI18n::lang() === ''`), migratie v33 voor alle oefeningen (vingerafdrukken blijven
  kloppen), `python3 tools/tags_een_schrijfwijze.py` voor `data/exercises/*.json.gz`; de vaste vormen staan in
  `data/i18n/content-en.json.gz` (tags) met hun Engels. Lijst wijzigen: in TC en hier gelijk houden.
  Ronde A → OBC `1.7.0` (TC `v1.29.1`, inhoud; met `port_js.py` vanaf TC v1.27.1, basis v1.23.2): oefening in de vorm van
  TC 1.26 (velden `situation`/`setup`/`easier`/`harder`, `ExerciseService::TEXT`/`upgrade()`/`split_rules()`, Als-dan in
  `question` = Decision-making accent, `card` alleen minuten/materiaal, fase per leeftijd uit `Classifier::ages_for`; editor in
  vier stappen Naam/Uitvoering/Kenmerken/Diagrammen; geen oefenkaart meer: `ExerciseCardPrint`, `ecSheet` en QR weg;
  migratie v34, `origin_hash` opnieuw waar hij klopte). Delen blijft per coach (geen verplicht delen zoals in TC).
  Woordenboek 1.3 in `Terms` (v35), leerlijn 4.3 met nagelopen leerdoelteksten en Als-dan als één zin (`adLine`; v36
  `adopt_bundled`), Leerlijnen met gemengde fasen (`lrnPhases`/`lrnPhPill`), leeraccent per leeftijd (`accent` bij het
  leerdoel), nieuw-label bij vaardigheden; vaardigheid hernoemen in Leerlijn beheren; startpakket in de vorm van 1.26
  (`Exchange::older_question`, tot 1000 oefeningen per bestand). Ronde B → OBC `1.8.0` (TC `v1.29.1`): planbord opent op Per week
  (`SpWeekPlan` met `coach` = `isCoachSimple(club)`, d.w.z. elke werkplek behalve de centrale bank; `WeekPlan::build`,
  `GET season-plan/weken` en `…/weken/trainingen` via `SeasonPlanService::week_plan`/`week_trainings`/`parts`, training 1
  leren en verbeteren `ExampleTraining::build`, training 2 toepassen en beslissen `apply`). Week aanpassen (TC-tabel
  `tcm_season_weeks`) is niet overgenomen: `can_edit` is false, `SpWeekEdit` staat er maar wordt niet getoond. Trainingen
  van de week als kaarten met Naar het hoofddoel (`wkCtxSet`, sessionStorage `obc_wk_<club>`); leerdoelpagina voor de
  coach in vijf stappen (`coachView`, `cStep`/`cPick`/`cWk`/`cTr`), teamvoortgang per vaardigheid (`trained()` met
  `skills` per leerdoel). `POST trainings` neemt nu `blocks` en `title` aan (overnemen van een voorbeeld- of
  weektraining). Geen migratie.
  Ronde C (TC `v1.29.6`, branch `claude/ronde-c-tc-1.29.6`, nog geen versienummer): trainingen van de week en de voorbeeldtraining
  beginnen met een warming-up (`ExampleTraining::warmup`/`warm_score`/`warm_minutes`: tikspel of bewegingsspel van de leeftijd,
  elke week een ander, vanaf U16 daarna 5 min 1-tegen-1/2-tegen-2; blokken hebben een `key` warm/open/practice/close/back of
  warm/apply/back: zoek het oefenblok op `key`, niet op positie, ook in `week_trainings` en `cPx` in `coachView`); onder
  Trainingsdoelen per thema de leerdoelen en vaardigheden (`theme_name` uit `WeekPlan::build`, `coachGoals`); knop Coachkaart
  afdrukken in de blauwe balk (`SpCoachCardBtn`, coachkaart zonder aantekeningen); weekplanning altijd op de huidige week, met
  vakantieweken als tegel/kaart (`skip` in `season-plan/weken`); vaste knop Opslaan bovenaan een training; link per geoefende
  play (`PlaybookService::play_sig`/`play_token`, route `obc/v1/playbook/play/<id>-<sig>`, `share.plays`, knop Link van deze
  play in `PlayView` via `extra`). Niet overgenomen: Mijn team in een kort menu (OBC heeft geen kort coachmenu), tekst per
  leeftijd in Leerlijn beheren (alleen voor het runbook), licentiecheck. Geen migratie.
  Ronde D (TC `v1.30.0`–`v1.32.1`, branch `claude/ronde-d-wedstrijden`, op ronde C, nog geen versienummer): menu-item
  Wedstrijden uit de NBB-database (`Matches\NbbFeed`, `Matches\MatchService`, migratie v37: `obc_matches`, `obc_standings`,
  `obc_match_reviews` met plan/verslag/`videos_json`/`files_json`, kolom `teams.nbb_team`). De coach koppelt zelf zijn
  vereniging (`clubs.settings.nbb`, direct in de json: OBC heeft geen `forget_settings`) en teams onder Wedstrijden →
  Koppeling; ophalen elke 3 uur (cron `obc_nbb_sync`, schema `obc_3h`). Lijsten tonen alleen wedstrijden van gekoppelde
  eigen teams (`team_id IS NOT NULL` in `list()`). Per team `#/wedstrijden/<team-id>` (`TeamMatchPage` rond `TeamMatches`:
  Programma/Uitslagen/Stand), wedstrijd openen = `MatchSheet` (wedstrijdkaart, wedstrijdplan, Na afloop met nabespreking die
  `seen_match` in de blokevaluatie zet, verslag, video's, bestanden via `Infrastructure\AttachmentStore`), afdrukken
  `MatchReportPrint`; Wedstrijden deze week op het Planbord (`CoachMatches`). Niet overgenomen: modules, TC-dashboard
  `MatchOverview`, automatisch koppelen bij een nieuwe vereniging, back-up, filter Mijn teams.
- Daarvoor: TC Portaal `v0.72.1` ↔ OBC `1.3.0`: Leerdoel,
  diagram afspelen (verdediging en aanval spelen mee), termen "maakt een drive", video's met meerdere vaardigheden
  (`skill_ids` + `skill_titles`, migratie v26), opmaak bij "Waar let je op", video vanaf een startmoment in de
  training, klikbare links in trainingen, tekeningen in de spelerslink van het playbook. Daarvoor: TC `v0.69.1` ↔
  OBC `1.2.2`.
- De gereedschappen staan in de TC-repo (`tools/port-to-obc/`, zie de CLAUDE.md daar). Werk na afloop de regel
  hierboven en die in de TC-repo bij.
