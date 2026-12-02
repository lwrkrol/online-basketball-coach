# Online Basketball Coach — WordPress-plugin

Remake van onlinebasketballcoach.nl voor zelfstandige coaches, gebouwd op de code van de **TC Manager**-plugin (TC Portaal). De vijf modules komen uit TC Manager en werken hetzelfde; de rest van TC Portaal (teamindeling, vergaderingen, documenten, abonnementen, enz.) zit er niet in.

| Module | Uit TC Manager | Wat het doet |
|---|---|---|
| Opleidingsplan | `PlanService`, `PlanImport` | Hoofdstukken, opleidingslijn per leeftijdscategorie (kolommen of matrix), concept → vaststellen (archiveert de vorige versie, trainers bevestigen lezen), import uit Word, Masterplan-sjabloon, pdf |
| Planbord | `SeasonPlanService` | Seizoensplanning: vaardigheden per blok en week, afvinken per team; gekoppeld aan trainingen |
| Vaardigheden | `SkillLibrary`, `SkillMedia` | Bibliotheek met categorie, tags, leerpunten, afbeeldingen, video, diagrammen; import uit Excel/csv en WordPress-export; eigen of gedeelde vaardigheden |
| Oefeningen | `ExerciseService`, `DiagramVision` | Oefenbank per spelmoment, tekentool, afbeeldingen, video, filters, print, kopiëren, import uit pdf-oefenbladen, optioneel tekeningen herkennen met AI |
| Trainingen | `TrainingService` | Per team en datum, blokken, oefeningen/vrije onderdelen/plays, sjablonen, kopiëren, print, "gegeven" |
| Wiki | `WikiService`, `WikiPdf` | Eigen kennisbank: pagina's in een boom, tags, zoeken, afbeeldingen, video, links, pdf |
| Playbooks | `PlaybookService` | Plays per team in vijf categorieën, stappen als diagram, afspelen, spelerskaarten, geheime spelerslink |

## Installeren

1. WordPress 6.5+, PHP 8.1+, MySQL/MariaDB (InnoDB).
2. Plugins → Nieuwe plugin → Plugin uploaden → `online-basketball-coach-1.0.0.zip` → Activeren.
3. Bij activeren worden de tabellen `wp_obc_*` gemaakt en een pagina **Coach** met `[online_basketball_coach]`. Die pagina toont de app op het hele scherm (eigen menu en kopbalk). Liever binnen je thema? `add_filter( 'obc_full_screen', '__return_false' );`
4. **Basketball Coach** in wp-admin: app-pagina, zelf aanmelden aan/uit, optioneel Anthropic-sleutel, overzicht van werkruimtes en een werkruimte voor iemand aanmaken.

## Alleen voor zelfstandige coaches

- De plugin is bedoeld voor **zelfstandige coaches**. Clubcoaches sluiten aan bij **TC Portaal** (tcportaal.nl) van hun vereniging; de app verwijst ze daar naartoe (welkomstscherm, inlogscherm, menu).
- Een ingelogde coach zonder omgeving ziet een welkomstscherm en maakt zijn eigen omgeving aan (één per coach; uit te zetten in de instellingen). Hij krijgt de NBB-leeftijdscategorieën (U10 t/m senioren), de vaardigheidscategorieën en het huidige seizoen (1 augustus – 31 juli).
- Er zijn geen leden, rollen of uitnodigingen: de coach is eigenaar van alles en trainer van elk team dat hij aanmaakt.
- De platformbeheerder ziet in wp-admin alle coaches en kan voor een bestaand account een omgeving aanmaken.

## Oefeningen bij het Masterplan

Het sjabloon bevat oefeningen (`exercises` in `nbb-masterplan-2026.json`): 18 voor Box-Out & Positioning (3 per leeftijdscategorie, U10 t/m senioren) en 4 voor Decision-Making onder druk. Bij een nieuw concept uit het Masterplan komen ze bij de eigen oefeningen van de coach, gekoppeld aan hun vaardigheden en leeftijdscategorieën, met diagrammen en tags. Een oefening met dezelfde naam blijft ongewijzigd. Wordt het concept verwijderd, dan gaan ongewijzigde oefeningen die in geen training staan mee (`origin_plan_id`/`origin_hash`, migratie v5).

## Basisplanning (planbord)

*Planbord → Planning per leeftijd → Basisplanning uit het Masterplan* (`GET/POST season-plan/basis`) zet per leeftijdscategorie de vaardigheden die in die leeftijd nieuw zijn in de vier blokken (Basis leggen, Leren beslissen, Toepassen in wedstrijden, Verbeteren en evalueren): de 52 Masterplan-vaardigheden en de 115 van de vaardighedenbank (`season_plan` in het sjabloon). Eerst een overzicht per leeftijd en blok; de coach kiest de leeftijdscategorieën. Wat al op het planbord van die leeftijd staat, blijft staan; ontbrekende vaardigheden komen eerst in de bibliotheek. Seizoenen met de oude bloknamen krijgen de namen uit de tekst van het Masterplan.

## Oefeningen zoeken en tags

De oefeningenbank toont pas oefeningen als de coach zoekt of filtert (spelmoment, vaardigheid, leeftijd, tag, bron). Oefeningen hebben tags (kolom `tags`, migratie v4); zoeken doorzoekt ook de tags, en een tag in een oefening opent de oefeningen met die tag. Geïmporteerde oefeningen van onlinebasketballcoach.nl krijgen de tags van de oude site, plus de naam van een vaardigheid die daar niet meer bestaat.

## Centrale bank: vaardigheden, oefeningen en leeftijden

De centrale bank (omgeving `obc_central_club`) wordt beheerd door de sitebeheerder: de leeftijdscategorieën, de 128 vaardigheden van onlinebasketballcoach.nl (en wat de beheerder zelf toevoegt), de 1065 oefeningen van onlinebasketballcoach.nl, gekoppeld aan die vaardigheden en via hun startleeftijd aan leeftijdscategorieën, en de 52 Masterplan-vaardigheden.

- **Nieuwe coach**: krijgt een kopie van alle centrale vaardigheden behalve die van het Masterplan (`CentralBank::copy_to`, met afbeeldingen en koppelingen). De centrale oefeningen ziet hij direct, gekoppeld aan zijn kopieën (`central_id`) en zijn leeftijdscategorieën (op code).
- **Masterplan laden is een keuze** (Opleidingsplan of wizard): dan komen het concept-opleidingsplan, de 52 Masterplan-vaardigheden (gekopieerd uit de centrale bank) en de 22 Masterplan-oefeningen (Box-Out & Positioning, Decision-Making) in de omgeving van de coach. Wie het concept verwijdert, raakt de ongewijzigde Masterplan-vaardigheden en -oefeningen weer kwijt.
- **Basisplanning onlinebasketballcoach.nl** (`basis_obc` in het sjabloon, script-uitvoer van `plan/basis_obc.py`): alle 128 vaardigheden in de leeftijd waarin ze beginnen, verdeeld over de vier blokken (1 basis, 2 beslissen/1-tegen-1, 3 samenspelen, 4 wedstrijdsituaties en evaluatie); U20, U22 en Senioren krijgen een herhaling van belangrijke vaardigheden (18–20 per leeftijd). Een nieuwe omgeving krijgt deze planning direct op het planbord (`SeasonPlanService::seed_basis`); de coach past hem daar aan (slepen, verwijderen, toevoegen, overnemen van een andere leeftijd). Migratie v9 vult lege planborden van bestaande coaches.
- **Planbord**: altijd beschikbaar, ook zonder opleidingsplan. De basisplanning per leeftijd gebruikt de vaardigheden van onlinebasketballcoach.nl, en met het Masterplan geladen ook de Masterplan-vaardigheden.
- **13 vaardigheden terug**: Cross over dribbel, Jump shot, Close Out, Backdoor cut, Handoff pass, Set shot, Help and recover, Boxing-Out, Stoppen en Pivoteren, Hesitation dribbel, Screenen, Slides en Baseball pass (lange pass) stonden eerder alleen als inhoud bij een Masterplan-techniek; nu zijn het weer eigen vaardigheden van onlinebasketballcoach.nl, zodat de oefeningen daaraan gekoppeld kunnen worden. Oefeningen bij een verwijderde vaardigheid (1 tegen 1, 5-out enz.) hangen aan de vaardigheid die er het dichtst bij ligt.
- **Geen dubbele vaardigheden**: deze 13 vaardigheden staan in het sjabloon met `masterplan` = de Masterplan-techniek die hetzelfde is (bijv. Cross over dribbel = Crossover). Bij het laden van het Masterplan wordt die vaardigheid gebruikt en in het concept gezet op de leeftijden van het Masterplan; de techniek komt er niet als tweede bij (ook niet in de centrale bank, de basisplanning of bij de Masterplan-oefeningen). Migratie v8 voegt bestaande dubbelen samen (`CentralBank::dedupe`): opleidingsplan, planbord, oefeningen en plays wijzen daarna naar de vaardigheid van onlinebasketballcoach.nl.
- **Alleen de sitebeheerder past centrale inhoud aan**: vaardigheden uit de centrale bank (bron Masterplan of vaardighedenbank, of met `central_id`) en de Masterplan-oefeningen (`origin_plan_id`) zijn voor trainers alleen-lezen: niet bewerken, niet verwijderen, ook niet via het opleidingsplan of een import (`SkillLibrary::locked`, `ExerciseService::locked`). Trainers kunnen ze wel in hun plan en op het planbord zetten, in trainingen gebruiken en een oefening kopiëren naar een eigen versie. Eigen en geïmporteerde vaardigheden en eigen oefeningen blijven bewerkbaar.
- **Wijzigen in de bank**: gaat door naar elke kopie bij de trainers.
- **Herkomst**: kolom `source` (masterplan, bank, own, import) plus `central_id`; in de bibliotheek een label per vaardigheid en een filter *Bron*. *Uit de centrale bank* haalt ontbrekende vaardigheden terug (Masterplan-vaardigheden alleen als het Masterplan is geladen).
- **Importeren**: één knop; .xml of WordPress-inhoud → WordPress-import, csv/txt → Excel/csv-import, .xlsx → melding om als CSV op te slaan.
- Migratie v7 voert dit door op een bestaande site: Masterplan-oefeningen uit de bank naar de coaches die het Masterplan hebben geladen, oefeningen opnieuw gekoppeld, en ongebruikte, ongewijzigde Masterplan-kopieën weg bij coaches zonder Masterplan.

## Oefeningen van onlinebasketballcoach.nl

In de centrale oefeningenbank heeft de sitebeheerder de knop *Oefeningen van onlinebasketballcoach.nl* (`GET/POST exercises/import-obc`). Bron: `data/exercises/onlinebasketballcoach.json.gz`, gemaakt uit een volledige export van de oude site (hulp-plugin *OBC Oefeningen-export*). De Fabric.js-diagrammen zijn omgezet naar bewerkbare diagrammen; waar geen tekening was, komt het plaatje mee. Import in porties van 15; al geïmporteerde oefeningen (optie `obc_ex_import`) worden overgeslagen. Afbeeldingen komen uit de uploads-map als de plugin op de oude site draait, anders worden ze gedownload. Ontbrekende vaardigheden uit het sjabloon worden eerst aan de bank toegevoegd.

## Gebruiker verwijderen

Verwijder je een gebruiker in wp-admin (Gebruikers → Verwijderen), dan verwijdert de plugin ook zijn coachomgeving: teams, seizoenen, spelers, opleidingsplannen, vaardigheden, oefeningen, trainingen, playbooks, wiki, planbord, logboek, logo en bestanden (`uploads/obc-private/<id>`). Het verwijderscherm waarschuwt hiervoor.

- Gedeelde oefeningen gaan naar de centrale oefeningenbank (zonder auteur). Ze houden hun id, dus trainingen van andere coaches die ze gebruiken blijven kloppen. Afbeeldingen gaan mee; gekoppelde vaardigheden en leeftijdscategorieën worden op naam gekoppeld aan die van de bank, en een vaardigheid die de bank nog niet heeft wordt erin gekopieerd.
- Een omgeving met andere leden (zoals de centrale bank) blijft bestaan; alleen het lidmaatschap en de trainerskaart gaan weg. Oefeningen van een verwijderde beheerder in de centrale bank blijven staan.

## Geen wp-admin voor coaches

Coaches komen nooit in wp-admin: na het inloggen en bij elk bezoek aan wp-admin (dashboard, profiel) gaan ze naar de app, en de WordPress-balk bovenaan is voor hen verborgen. Sitebeheerders (`manage_options` of `obc_platform_admin`) houden wp-admin. AJAX, formulieren (admin-post) en de REST API blijven werken. Uitzetten: `add_filter( 'obc_lock_admin', '__return_false' );`

## Wiki

Uit TC Portaal: een eigen wiki per coach (menu *Wiki*) voor je coachingsvisie, teamafspraken, aantekeningen van clinics enz. Pagina's in een boom met subpagina's en volgorde, tags, zoeken (titel, tags en tekst), opmaak met de teksteditor (kopjes, lijsten, tabellen, links), afbeeldingen (png/jpg, afgeschermd opgeslagen), video's (een YouTube- of Vimeo-link op een eigen regel wordt afgespeeld), links naar andere pagina's met `[[Titel]]` en naar vaardigheden met `[[vaardigheid:Naam]]`. De hele wiki, een tak of een tag als pdf (met mPDF) of als afdrukpagina.

**Wiki voor alle coaches:** de sitebeheerder schrijft pagina's in de werkruimte *Centrale oefeningenbank* (menu *Wiki*). Elke coach ziet die in zijn eigen wiki onder *Voor alle coaches*: lezen, zoeken, afbeeldingen en `[[Titel]]`-links werken; aanpassen kan alleen de sitebeheerder. Techniek: migratie v3 (tabel `wiki_pages`), `Domain/Wiki/WikiService`, `WikiPdf`, routes `…/wiki`.

## Teams: trainingstijden en locaties

Bij een team leg je een of meer trainingstijden vast (dag, van–tot, locatie). Een nieuwe locatie maak je direct in het teamformulier aan; beheren (naam, adres, verwijderen) onder *Instellingen → Locaties*. Met de trainingstijden stelt *Trainingen* de volgende datums en tijden voor.

## Oefeningen: centrale bank en delen

- **Centrale oefeningenbank:** een aparte werkruimte van de site. Sitebeheerders (WordPress-beheerders, recht `obc_platform_admin`) zijn er automatisch lid van en kiezen haar bovenaan in de app (of via *Basketball Coach → Centrale oefeningenbank beheren*). Oefeningen die daar staan, ziet elke coach. Bij het aanmaken krijgt de bank de vaardigheden van het Masterplan, zodat oefeningen aan dezelfde vaardigheden hangen als bij de coaches.
- **Oefeningen van een coach** zijn standaard privé: alleen de coach en de sitebeheerders zien ze. Met **Delen met andere coaches** in de oefening ziet elke coach haar, met de naam van de maker.
- Een oefening van een ander (centraal of gedeeld) kun je bekijken, afdrukken, in een training zetten of **kopiëren** naar je eigen bank; aanpassen kan alleen de eigenaar. De sitebeheerder neemt een oefening van een coach op in de centrale bank met *Opnemen in centrale bank* (een kopie, met afbeeldingen).
- Vaardigheden en leeftijdscategorieën van een oefening uit een andere omgeving worden gekoppeld op naam van de vaardigheid en code van de leeftijdscategorie (U10 … SE).
- Stopt een coach met delen of verwijdert hij de oefening, dan blijft ze in trainingen van anderen staan als vrij onderdeel met tekst en diagrammen.
- Filter **Bron** in de oefeningenbank: mijn oefeningen, centrale bank, gedeeld door coaches (en voor sitebeheerders: van coaches, niet gedeeld).

## Technische vaardigheden uit het Masterplan

Het Masterplan-sjabloon bevat naast de 27 spelprincipes 25 technische vaardigheden (categorie *Techniek*, tags per groep: Dribbelen, Passen, Afronden, Schieten, Zonder bal, Verdedigen, Rebounden), zoals crossover, baseball pass en jumpshot. Elke techniek begint in de leeftijdscategorie waar ze wordt aangeleerd en wordt herhaald in de oudere categorieën; de leerpunten zeggen per categorie kennismaken / aanleren / onder druk / verfijnen, en de techniek is gekoppeld aan de spelprincipes waar ze bij hoort. Technieken die het Masterplan niet bij naam noemt, zijn afgeleid uit de technieklijsten per categorie.

- Een nieuw concept uit het Masterplan krijgt ze vanzelf.
- In de centrale bank (sitebeheerder): *Vaardigheden → Masterplan-technieken toevoegen* en *Vaardighedenbank toevoegen*. Vaardigheden met dezelfde naam blijven ongewijzigd; met een concept-opleidingsplan komen ze daar in de juiste leeftijdscategorie.
- **Inrichten (wizard, `#/start`)**: Omgeving → Opleidingsplan (concept uit het Masterplan, met overzicht; of overslaan) → Klaar. De vaardighedenbank is geen aparte stap meer: een nieuwe coach krijgt die al uit de centrale bank.
- **Overzicht vóór het toevoegen**: *Masterplan-technieken toevoegen* en *Vaardighedenbank toevoegen* tonen eerst alle vaardigheden (`GET skills/template?group=techniek|obc|masterplan`): categorie, leeftijd en herhalingen, aantal leerpunten/video's/afbeeldingen, koppelingen, en of ze al in de bibliotheek staan. Zoeken en filteren op categorie en leeftijd; de coach vinkt aan welke nieuwe vaardigheden erbij komen (`POST skills/template {group, titles}`).
- *Vaardigheden → Vaardighedenbank toevoegen*: 115 vaardigheden van onlinebasketballcoach.nl (uit de WordPress-export van november 2026) met uitleg, leerpunten, video's en afbeeldingen, per leeftijdscategorie (U08 → U10) en gekoppeld aan de Masterplan-principes en -technieken. Ze zitten in het sjabloon als groep `obc` en komen niet automatisch in een nieuw Masterplan-concept. 13 vaardigheden die hetzelfde zijn als een Masterplan-techniek (bijv. Cross over dribbel → Crossover, Jump shot → Jumpshot) zijn niet dubbel opgenomen: hun uitleg, leerpunten en video zitten in die techniek. De afbeeldingen zitten in de plugin (`data/skill-images/`, 1200 px jpg) en worden bij het toevoegen direct gekopieerd; alleen die van Circle Movement wordt nog van onlinebasketballcoach.nl opgehaald.

## Masterplan-concept verwijderen

Vaardigheden die een sjabloon (het Masterplan) met een concept in de bibliotheek zet, onthouden bij welk concept ze horen en hoe ze eruitzagen. Verwijder je dat concept, dan gaan die vaardigheden mee, behalve als je ze hebt aangepast (tekst, categorie, tags, leerpunten, media, verwante vaardigheden) of gebruikt in een ander plan, het planbord, een oefening of een play. Die blijven als je eigen vaardigheid staan. (Migratie v2: `skill_library.origin_plan_id`, `origin_hash`.)

## Architectuur

Zelfde opbouw als TC Manager:

| Laag | Map |
|---|---|
| REST API `/wp-json/obc/v1` | `includes/Api/V1/Router.php` |
| Kern (werkruimte, leden, seizoenen, teams, categorieën) | `includes/Domain/Core` (nieuw) |
| Modules | `includes/Domain/Plans` (uit TC Manager) |
| Rechten | `includes/Infrastructure/Authorization/Policy.php` |
| Opslag (altijd gebonden aan één werkruimte) | `includes/Infrastructure/Repositories/Repository.php` |
| Migraties | `includes/Infrastructure/Migrations/Migrator.php` |
| App (React via `wp.element`, geen build-stap) | `assets/app/app.js`, `app.css` |

Aanpassingen ten opzichte van TC Manager: namespace `OBC\`, tabellen `wp_obc_*`, sport vast basketbal, één gebruiker per omgeving (geen leden, rollen of delen), vaststellen zonder besluitenregister, geen meldingen/demo/abonnement.

## Pdf

Opleidingsplan en planbord als pdf werken met **mPDF**. Zonder mPDF verdwijnt die knop; oefeningen, trainingen en playbooks print je altijd via de browser (ook als pdf). mPDF toevoegen: `composer require mpdf/mpdf` in `wp-content/obc-vendor/` (blijft staan bij updates) of in de pluginmap.

## Verwijderen

Plugin verwijderen in wp-admin verwijdert alle tabellen en instellingen. Geüploade bestanden blijven in `uploads/obc-private/`.


## Trainingen: locatie, voorbereiding en reflectie (migratie v11)

- **Locatie**: een training heeft een locatie (`trainings.location_id`). Bij een nieuwe training komt die uit het trainingsrooster van het team (tijdstip van die dag); de coach kiest een andere of geen. Staat in de lijst, bij Gegevens en op de afdruk. Bestaande trainingen krijgen bij de migratie de locatie uit het rooster.
- **Voor de training** (`trainings.notes`, json): mededelingen, afwezig (één speler per regel) en aandachtspunten. De kaart toont wat bij de vorige training van het team bij *Wat kan beter* en *Aandachtspunten* stond, met een knop om het over te nemen. Mededelingen, afwezig en aandachtspunten staan op de afdruk.
- **Reflectie** onder de blokken: wat heb ik geleerd, wat ging goed, wat kan beter. Niet op de afdruk; *Wat kan beter* komt terug bij de volgende training.
- Sjablonen hebben geen locatie, voorbereiding of reflectie.


## Oefeningen importeren uit pdf (elke pdf)

- **Met Claude** (Anthropic API-sleutel in wp-admin → Basketball Coach, dezelfde als voor het herkennen van tekeningen): de app stuurt de pdf naar `POST exercises/read-pdf` (`ExercisePdfReader`, max. 20 MB / 100 pagina's, 30 pdf's per omgeving per dag). Claude vindt elke oefening, in elke opmaak en taal en ook op gescande pagina's, en geeft per oefening in het Nederlands (met de afgesproken basketbaltermen): naam, doel, beschrijving, variatie, aandachtspunten, coachvraag, spelmoment, aantal spelers, intensiteit, pagina's, een voorstel voor vaardigheden (uit de bibliotheek) en leeftijdscategorieën, en tags. Tekeningen haalt de app zelf uit de pdf en zet ze bij de oefening van die pagina (met herkenning tot bewerkbaar diagram). Gaat het lezen met Claude mis, dan valt de app terug op de tekst.
- **Lange pdf's met Claude** (clinic-notes, nieuwsbrieven, boeken): de app leest ze in delen van 12 pagina's. De eerste aanroep bewaart de pdf een uur in `uploads/obc-tmp/` (afgeschermd) en geeft een token; de volgende delen sturen het token. De pdf staat in Claude's cache, zodat de volgende delen goedkoper zijn. Per deel alleen de oefeningen die daar beginnen; dubbele namen vallen weg.
- **Clinic-notes zonder Claude**: lukt het niet met koppen per pagina, dan zoekt de app drill-markeringen: "Drill: …", "Drill 3 – …", "Oefening: …", korte titels met drill/oefening en grote koppen in hoofdletters. Elke markering start een oefening tot de volgende (of een grote andere kop); kop- en voetregels die op drie of meer pagina's terugkomen tellen niet mee. Tekeningen gaan naar de oefening op die pagina.
- **Zonder Claude**: de tekst per kop, met Nederlandse en Engelse koppen (Doel/Objective, Organisatie/Setup, Uitvoering/Instructions, Aandachtspunten/Coaching points, Variatie/Progressions …). Elke pagina met eigen koppen wordt een aparte oefening; voorpagina's zonder koppen vallen weg. Gescande pdf's (zonder tekst) gaan alleen met Claude.
- Alleen de sitebeheerder ziet *Importeren uit pdf* (ook de route weigert anderen); coaches importeren geen oefeningen maar maken ze zelf met *+ Oefening*.
- Altijd eerst een voorbeeld per oefening; de sitebeheerder past naam en spelmoment aan en kiest welke erbij komen.


## Planbord en Masterplan (migratie v12)

Wie het Masterplan laadt, krijgt het ook op het planbord (`SeasonPlanService::apply_masterplan`): per leeftijdscategorie de spelprincipes en technieken in het blok van de Masterplan-planning. De 13 vaardigheden van onlinebasketballcoach.nl die voor een Masterplan-techniek staan (Cross over dribbel = Crossover, Jump shot = Jumpshot …) gaan van hun plek in de basisplanning naar de leeftijd en het blok van het Masterplan, tenzij de coach ze verplaatst of afgevinkt heeft. Herhalingen in U20/U22/Senioren en de eigen planning van de vaardighedenbank blijven staan; een lege leeftijdscategorie krijgt de hele planning. Migratie v12 doet dit voor coaches die het Masterplan al hadden geladen.

## Help en handleidingen

- Op elk scherm staat rechtsboven een **?**: korte uitleg over dat scherm, een link naar de handleiding, en links naar Veelgestelde vragen, Wat is nieuw en Contact. Een oranje stip betekent dat er een nieuwe versie is.
- `#/help` heeft de tabbladen Handleidingen, Veelgestelde vragen, Wat is nieuw en Contact.
- De starttekst staat in `data/help/help.json`: schermteksten, 10 handleidingen, 16 vragen en de changelog. Bij elke plugin-versie worden nieuwe handleidingen en vragen als berichten toegevoegd onder **Basketball Coach → Handleidingen / Veelgestelde vragen**. Teksten die niemand heeft bewerkt, volgen een nieuwere tekst uit help.json; bewerkte teksten blijven staan, met een melding dat er een nieuwere standaardtekst is. **Basketball Coach → Schermteksten** past de uitleg achter het vraagteken aan.
- Contact mailt de vraag naar **E-mail voor vragen** (Instellingen; leeg = beheerdersadres), met de naam van de coach, de omgeving, het scherm en de browser. Er wordt niets opgeslagen. Maximaal 10 vragen per uur per coach.

## Mijn account

`#/account`, bereikbaar via de initialen rechtsboven. Help staat in het menu onder Mijn omgeving.

- Naam (voornaam, achternaam en naam in de app).
- E-mailadres wijzigen, met het huidige wachtwoord. Het nieuwe adres geldt pas na een klik op de bevestigingslink (24 uur geldig); een openstaande wijziging kan worden ingetrokken.
- Wachtwoord wijzigen (minstens 10 tekens). Andere apparaten worden uitgelogd; deze browser blijft ingelogd.
- Overzicht van de eigen coachomgeving.
- Account verwijderen, met wachtwoord en het woord VERWIJDER. De WordPress-gebruiker en de eigen omgeving worden verwijderd (AccountCleanup); gedeelde oefeningen gaan naar de Oefeningenbank. Een sitebeheerder kan zichzelf hier niet verwijderen.
- REST: `GET/PATCH /account`, `POST/DELETE /account/email`, `POST /account/password`, `POST /account/delete`, `GET /help`, `POST /support`.

## Zaalversie van een training

Een leesversie voor tijdens de training (`#/trainingen/{id}/zaal`). Op telefoon en tablet (tot 1020 px breed) opent een training altijd zo; `#/trainingen/{id}/bewerken` is de bewerkweergave. Op de pc opent de knop **Zaalversie** hem.

- Volledig scherm, grote letters, per blok de starttijd; tijdens de training staat bij het huidige blok **Nu**.
- Mededelingen, afwezigen, aandachtspunten en wat de vorige keer beter kon staan bovenaan.
- Per oefening de notitie en het doel; **Uitleg** klapt beschrijving, coachvraag, variatie en diagrammen (vergrootbaar) open.
- Afvinken per oefening, met een teller rechtsboven; bewaard in de browser per training.
- Het scherm blijft aan via de Wake Lock API (https, de meeste moderne browsers).
- Onderaan: Training gegeven en Reflectie invullen. Niet-opgeslagen wijzigingen worden gemeld, met een knop om op te slaan.

"Wat is nieuw" toont per versie een kaart met datum, titel en items met het label Nieuw, Beter of Opgelost (`{"type": "nieuw|beter|opgelost", "text": "…"}` in help.json; gewone tekst kan ook).

## Dashboard: wiki voor alle coaches

Het dashboard toont de vijf laatst gewijzigde pagina’s uit de wiki voor alle coaches (de wiki van de centrale werkruimte), met een korte tekst, datum, wie het wijzigde en het label Nieuw (aangemaakt in de laatste 14 dagen) of Bijgewerkt.

## Beheer door de sitebeheerder in de app

- **Tags van de Oefeningenbank** (centrale werkruimte → Oefeningen → Tags beheren): elke tag met het aantal oefeningen; hernoemen (naar een bestaande tag = samenvoegen) en verwijderen. REST: `GET/POST /clubs/{central}/exercises/tags` (`{action: rename|delete, from, to}`), alleen sitebeheerder in de centrale werkruimte.
- **Help** (Help → Handleidingen / Veelgestelde vragen / Schermteksten): handleidingen en vragen schrijven, aanpassen, verwijderen (naar de prullenbak) en de volgorde wijzigen; de uitleg achter het vraagteken per scherm en de bijbehorende handleiding. Een leeg veld zet de standaardtekst terug. Het vraagteken heeft voor de sitebeheerder een link Tekst aanpassen. REST: `POST /help/guides`, `PATCH/DELETE /help/guides/{id}`, idem `/help/faq`, `POST /help/order`, `PUT /help/screens`.

## Playbook en oefeningen

- In een play zoek je oefeningen (op naam, tag, spelmoment of vaardigheid) en vaardigheden met een zoekveld in plaats van een lange keuzelijst.
- In een oefening staat onder **Playbook** aan welke plays ze gekoppeld is; **Aan playbook koppelen** toont de plays van je teams om aan of uit te vinken. REST: `GET /playbook/links?exercise_id=`, `POST /playbook/plays/{id}/exercise {exercise_id, on}`.

## Exporteren en importeren (oefeningen en plays, ook TC Portaal)

Onder Oefeningen en in het Playbook staan de knoppen **Exporteren** en **Importeren**. Het bestand
(`basketball-coach-exchange`, versie 1, JSON) is hetzelfde in Online Basketball Coach en TC Portaal (vanaf 0.56), dus
een coach neemt zijn oefeningen en playbook mee van de ene naar de andere, of naar een andere site.

- **In het bestand:** oefeningen met teksten, tags, spelmoment, spelers en intensiteit, diagrammen, video's en
  afbeeldingen (ingebed); plays met hun stappen en de oefeningen die ze gebruiken. Vaardigheden staan erin op naam,
  leeftijdscategorieën op code; ids gaan nooit mee.
- **Exporteren:** een coach exporteert zijn eigen oefeningen (de lijst zoals gefilterd, hoogstens 500) en de plays van
  een team dat hij traint of mag lezen. Oefeningen uit de centrale bank of van andere coaches gaan alleen mee als ze
  aan een geëxporteerde play hangen; de sitebeheerder kan alles exporteren wat hij ziet.
- **Importeren:** eerst een controle (wat nieuw is, wat er al is, welke vaardigheden onbekend zijn), dan toevoegen.
  Oefeningen komen bij de eigen oefeningen; een oefening die je al ziet onder dezelfde naam wordt niet dubbel
  toegevoegd en de plays gebruiken die. Plays komen bij een team dat je traint, met status Nieuw. Afbeeldingen worden
  gecontroleerd (png, jpg, gif, webp, hoogstens 10 MB) en teksten gaan door dezelfde opschoning als het formulier.
- **Code:** `includes/Domain/Plans/Exchange.php` (in TC Portaal dezelfde klasse), REST `exchange/export` en
  `exchange/import`.

## Leesweergave van teksten

Koppen in oefeningen en vaardigheden zijn vet en groter. Een alinea die alleen uit vette tekst bestaat (zo staan koppen in de geïmporteerde teksten van onlinebasketballcoach.nl) wordt als kop getoond; overgebleven page-builder-codes (`[vc_…]`, `[us_…]`) worden niet getoond.

## Sjablonen voor diagrammen

In de tekentool (oefeningen, vaardigheden, stappen van een play) staat de knop **Sjablonen**: de huidige tekening opslaan onder een naam, of een sjabloon kiezen (vervangt wat op het veld staat, met Ongedaan maken terug te draaien). Een sjabloon bewaart veld en objecten, zonder onderlegger en bijschrift. Coaches zien hun eigen sjablonen; sjablonen die de sitebeheerder in de centrale werkruimte opslaat, zijn er voor alle coaches. Tabel `obc_diagram_templates` (migratie v13), maximaal 200 per omgeving. REST: `GET/POST /clubs/{club}/diagram-templates`, `PATCH/DELETE /clubs/{club}/diagram-templates/{id}`.

## Betaald abonnement (Mollie)

Instellen in wp-admin → Basketball Coach → **Betaald abonnement**: aan/uit, Mollie API-sleutel (`test_…` of `live_…`, of `OBC_MOLLIE_KEY` in wp-config.php), prijs per jaar inclusief btw (invullen als 89,00 of 89.00) en valuta (EUR, USD of GBP; in dollars en ponden alleen creditcard en PayPal, want iDEAL, Bancontact en SEPA-incasso zijn alleen in euro's), omschrijving (bankafschrift en mail) en een optionele link naar de voorwaarden (dan verplicht vinkje bij aanmelden).

- **Aanmelden**: niet-ingelogde bezoekers zien op de app-pagina naast Inloggen het formulier Aanmelden (naam, e-mail, wachtwoord, voorwaarden; honeypot en maximaal 5 pogingen per uur per IP). Het account wordt gemaakt, de coach ingelogd en direct naar Mollie gestuurd. Na de betaling komt hij terug in de app (`#/abonnement/terug`), die de betaling bij Mollie controleert en daarna de coachomgeving laat aanmaken. Staat het abonnement uit, dan kan aanmelden alleen als WordPress-registratie aan staat (zonder betaling).
- **Eerste betaling** (`sequenceType: first`) geeft Mollie een machtiging. Is ze betaald, dan loopt het abonnement een jaar en maakt de plugin een Mollie-subscription (`interval: 12 months`, start op de verlengdatum). Elke betaalde verlenging verlengt met een jaar. Lukt een verlenging niet, dan krijgt de coach een mail en 14 dagen respijt (`past_due`), met een knop Nu betalen.
- **Opzeggen / weer aanzetten** in de app (Mijn account → Abonnement, `#/abonnement`). Opzeggen stopt de Mollie-subscription; het betaalde jaar blijft. Weer aanzetten maakt een nieuwe subscription met de bestaande machtiging, of start een nieuwe betaling als het jaar al voorbij is.
- **Zonder betaald jaar** is de eigen omgeving alleen-lezen: GET mag, elke wijziging (POST/PATCH/PUT/DELETE op `/clubs/{club}/…`) geeft 402 `subscription_required`, en de schrijfrechten vallen weg (`obc_can`). Een balk bovenaan de app wijst naar betalen. De centrale werkruimte valt hier buiten.
- **Gratis toegang**: sitebeheerders betalen nooit. In de lijst Coaches geef of ontneem je een coach gratis toegang, of geef je alle huidige coaches in één keer gratis toegang (handig voordat je het abonnement verplicht maakt).
- **Webhook**: `POST /wp-json/obc/v1/mollie/webhook` (Mollie stuurt alleen het id; de plugin haalt de betaling zelf op bij Mollie, idempotent). Stand per coach in user meta `obc_sub`, betalingen in `obc_payments` (laatste 50).
- **Mails**: bevestiging per betaling (ook verlengingen), opzegging, mislukte verlenging. Geen facturen.
- Een verwijderd account stopt de Mollie-subscription.
- REST: `GET /subscription`, `POST /subscription/pay|check|cancel|resume`.
- Zet in Mollie SEPA-incasso aan (voor verlengingen na iDEAL/Bancontact) en, voor creditcard, terugkerende betalingen.

## Aanmeldpagina: shortcode `[obc_aanmelden]`

Zet `[obc_aanmelden]` op een eigen pagina, met eigen tekst erboven, en kies die pagina in wp-admin onder **Aanmeldpagina**. De app-pagina toont dan naast Inloggen een blok "Nog geen account?" met de prijs en een knop naar die pagina. Zonder gekozen pagina staat het formulier op de app-pagina zelf.

- Opties: `title="…"` (kop van het formulier), `intro="…"` (tekst onder de kop), `login="0"` (zonder de link Inloggen).
- Een fout (bijvoorbeeld een bestaand e-mailadres) komt terug op dezelfde pagina, met naam en e-mail ingevuld.
- Ingelogd toont de shortcode een knop naar de app, of naar betalen als het abonnement nog niet betaald is.
- Het formulier vraagt akkoord met de algemene voorwaarden (en de privacyverklaring als die is ingesteld; anders de privacypagina van WordPress) en, bij een betaald abonnement, het verzoek om direct te beginnen (bedenktijd: bij herroepen naar rato betalen). Beide worden met datum en prijs bewaard in user meta `obc_signup_consent`; de bevestigingsmail van de eerste betaling noemt de bedenktijd en de link naar de voorwaarden.

### Herroepen, opzeggen met terugbetaling, herinnering

- **Herroepingsknop** (verplicht sinds 19 juni 2026): binnen 14 dagen na de eerste betaling staat in Abonnement (en in Mijn account) het blok *Herroepen binnen de bedenktijd* met **Abonnement herroepen** → **Herroeping bevestigen**. De coach betaalt naar rato voor de gebruikte dagen (prijs × dagen / 365, minimaal 1 dag); de rest gaat via de Mollie refund-API terug. De Mollie-subscription stopt, de omgeving wordt direct alleen-lezen, coach en sitebeheerder krijgen een mail. REST: `POST /subscription/withdraw {confirm:true}`.
- **Opzeggen na het eerste jaar** (consumenten: na stilzwijgende verlenging altijd opzegbaar met hooguit een maand): het abonnement stopt een maand na opzeggen, afgerond op de verlengdag; de volle maanden daarna (jaarbedrag van de laatste betaling × maanden / 12) gaan terug via Mollie. In het eerste jaar loopt het betaalde jaar uit, zonder terugbetaling. De app toont vooraf einddatum en bedrag.
- Lukt een terugbetaling via de API niet (bijvoorbeeld te weinig saldo bij Mollie), dan staat ze als *Wordt terugbetaald* in de betalingen en krijgt de sitebeheerder een mail om het in het Mollie-dashboard te doen.
- **Herinnering**: een dagelijkse taak (`obc_daily`, WP-cron) mailt 30 dagen voor elke automatische verlenging, één keer per verlengdatum.
- **Logboek**: dezelfde taak verwijdert regels uit het logboek die ouder zijn dan **Logboek bewaren** (wp-admin, standaard 12 maanden).

## Talen (Nederlands en Engels)

De app is in het Nederlands geschreven en volledig vertaald naar het Engels. De taal volgt de taal van de site
(Instellingen → Algemeen → Sitetaal); coaches kiezen zelf geen taal.

- **Wat wordt vertaald:** alle schermen, meldingen, e-mails (betaling, opzegging, herinnering, contactformulier),
  de aanmeld- en inlogpagina, en Help (schermuitleg, handleidingen, veelgestelde vragen en Wat is nieuw).
- **Meegeleverde inhoud:** de 128 vaardigheden van onlinebasketballcoach.nl (titel, uitleg, coachpunten), de 1065
  oefeningen uit de oefeningenimport (titel, doel, uitleg, variatie, bijschriften en teksten in tekeningen), tags,
  categorieën en de titels in het basisplan worden bij een Engelse site in het Engels aangeleverd. Dat gebeurt met
  een vertaallaag over de Nederlandse bronbestanden: `data/i18n/content-en.json.gz` (voor een andere taal
  `content-<taal>.json.gz`). De Nederlandse bronbestanden blijven ongewijzigd.
- **Wanneer:** de vertaling wordt toegepast op het moment dat inhoud in de database komt (vaardigheden en plan bij
  het vullen van de centrale bank, oefeningen bij de import). Staat er al Nederlandse inhoud in de database en is de
  sitetaal Engels, dan wordt die eenmalig omgezet (`ContentConvert`, optie `obc_content_lang`): vaardigheden en
  hun kopieën bij coaches krijgen een Engelse titel, en Engelse uitleg, coachpunten en tags als niemand die tekst
  heeft aangepast. Ook de categorieën (Techniek, Aanval, …), de leeftijdscategorie Senioren en de geïmporteerde
  oefeningen worden omgezet. Een Engelse dubbele vaardigheid naast de Nederlandse wordt samengevoegd: plannen,
  oefeningen en koppelingen blijven werken. Eigen vaardigheden en oefeningen van coaches blijven zoals ze zijn. Een
  Nederlandse site wordt niet omgezet.
- **Geen NBB buiten Nederland:** alleen een Nederlandstalige site werkt met Basketball Nederland. Bij een andere
  sitetaal (`ContentI18n::nbb()` is dan false; aan te passen met het filter `obc_nbb`) verdwijnt alles van de NBB uit
  de app: geen Masterplan als sjabloon bij het opleidingsplan of in de inrichting, geen knop Masterplan-technieken,
  geen bronfilter Masterplan, geen uitleg per spelmoment uit het Masterplan, leeftijdscategorieën heten Standaard in
  plaats van NBB, en de Engelse Help noemt het Masterplan niet. De centrale bank krijgt dan alleen de vaardigheden
  van onlinebasketballcoach.nl; Masterplan-vaardigheden die er al stonden en die niemand gebruikt, worden
  verwijderd. Het thema noemt de NBB nergens.
- **Wat niet wordt vertaald:** de inhoud van het Masterplan van Basketball Nederland (uitleg, coachpunten,
  Masterplan-oefeningen; volgt later in overleg met Basketball Nederland), afbeeldingen met Nederlandse tekst in
  oefeningen, wiki-pagina's en alles wat coaches of beheerders zelf invoeren of aanpassen.
- **Help:** bij een Nederlandse site komt Help uit de bewerkbare berichten (Basketball Coach → Handleidingen/Vragen,
  Schermteksten). Bij een andere sitetaal toont de app de meegeleverde Engelse tekst uit `data/help/help-en.json`;
  bewerken in de app staat dan uit. Pas voor Engels dat bestand aan.
- **Shortcodes:** `[obc_aanmelden]` en `[obc_signup]` doen hetzelfde. Geef bij een Engelse site zelf een Engelse
  `title` en `intro` mee, bijvoorbeeld `[obc_signup title="Sign up" intro="Create your account and pay right away."]`.
- **Mollie:** het betaalscherm volgt de sitetaal (`nl_NL`, `en_US`, `en_GB`, …).

### Bestanden in `languages/`

| Bestand | Inhoud |
|---|---|
| `online-basketball-coach.pot` | Sjabloon met alle teksten (PHP en JavaScript) |
| `online-basketball-coach-en_US.po/.mo`, `-en_GB.po/.mo` | Engelse vertaling voor PHP |
| `online-basketball-coach-en_US-<md5>.json`, `-en_GB-<md5>.json` | Engelse vertaling voor de app (JavaScript) |

De `<md5>` in de JSON-naam is de md5 van het pad `assets/app/app.js`; die verandert dus niet als app.js wijzigt.

### Teksten bijwerken of een taal toevoegen

Met WP-CLI, vanuit de pluginmap:

```bash
wp i18n make-pot . languages/online-basketball-coach.pot --domain=online-basketball-coach --exclude=node_modules,vendor
# werk de .po bij (bijv. met Poedit: Catalogus → Bijwerken vanuit POT-bestand) en vertaal de nieuwe teksten
wp i18n make-mo languages/
wp i18n make-json languages/ --no-purge
```

Voor een nieuwe taal (bijvoorbeeld Duits) maak je `online-basketball-coach-de_DE.po` vanuit de POT en draai je
daarna `make-mo` en `make-json`. Wil je ook Help vertalen, maak dan `data/help/help-de.json` en pas
`HelpService::json()` aan zodat die bij `de_*` dat bestand kiest.

In JavaScript geef je bij elke tekst het domein mee, anders neemt `make-pot` hem niet op:
`__('Opslaan', 'online-basketball-coach')`.
