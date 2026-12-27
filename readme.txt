=== Online Basketball Coach ===
Contributors: incite
Tags: basketball, coach, training, opleidingsplan, playbook
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 1.9.0
License: GPLv2 or later

Remake van onlinebasketballcoach.nl als WordPress-plugin, gebouwd op de modules van TC Manager.

== Description ==

Online Basketball Coach is voor **zelfstandige coaches**: één eigen omgeving per coach voor:

* **Opleidingsplan** – hoofdstukken (visie, leerlijnen, trainers …), opleidingslijn per leeftijdscategorie (per leeftijd of als matrix), concept → vaststellen → nieuwe versie, import uit Word, start vanuit het Masterplan Spelersontwikkeling Basketbal Nederland (27 spelprincipes), pdf (met mPDF).
* **Planbord** – seizoensplanning: vaardigheden uit het plan per blok en week, afvinken per team.
* **Vaardigheden** – bibliotheek met categorie, tags, beschrijving, leerpunten, afbeeldingen, video's en diagrammen; import uit Excel/csv en uit een WordPress-export.
* **Oefeningen** – centrale oefeningenbank van de site voor alle coaches, eigen (privé) oefeningen en oefeningen die coaches met elkaar delen; per spelmoment met de basketbal-tekentool (heel/half veld, spelers, loop-, pass-, dribbel- en screenlijnen), afbeeldingen, video's, filters, afdrukken, import uit pdf-oefenbladen (ook die van onlinebasketballcoach.nl).
* **Trainingen** – per team op een datum, in blokken met oefeningen uit de bank, vrije onderdelen of plays; kopiëren, sjablonen, afdrukken, "training gegeven".
* **Wiki** – eigen kennisbank met pagina's, subpagina's, tags, zoeken, afbeeldingen, video's en pdf.
* **Playbooks** – plays per team (aanval, verdediging, inbounds, special situations, fastbreak), stap voor stap getekend, afspelen, spelerskaarten, geheime spelerslink.

Elke coach maakt na het inloggen zijn eigen omgeving aan, met teams per seizoen. Coaches die bij een vereniging trainen, werken met het opleidingsplan van hun club in TC Portaal (https://tcportaal.nl).

== Installation ==

1. Upload de zip via Plugins → Nieuwe plugin → Plugin uploaden en activeer.
2. Er wordt een pagina "Coach" gemaakt met de shortcode [online_basketball_coach]; die toont de app op volledig scherm.
3. Ga naar Basketball Coach in wp-admin voor de instellingen en het overzicht van coaches.

== Changelog ==

= 1.9.0 =
* Wedstrijden (nieuw in het menu): het programma, de uitslagen en de standen van je teams uit de NBB-database. Koppel eerst je vereniging en je teams onder Wedstrijden → Koppeling.
* Open een wedstrijd voor de wedstrijdkaart en je wedstrijdplan (tegenstander, basisopstelling, aanval, verdediging, speciale situaties). Na afloop vul je de nabespreking en het verslag in, met video's en bestanden zoals het scoreformulier; plan en verslag druk je af als pdf.
* Planbord: elke training begint met een warming-up (tikspel of bewegingsspel van de leeftijd), onder Trainingsdoelen zie je thema, leerdoel en vaardigheden, en de week opent altijd op de huidige week, met vakantieweken. Ook Wedstrijden deze week en de knop Coachkaart afdrukken staan erbij.
* Trainingen: de knop Opslaan staat vast in beeld. Playbooks: elke geoefende play heeft een eigen link voor je spelers.

= 1.8.0 =
* Planbord → Per week: het Planbord opent nu op de week. Je ziet de trainingsdoelen van deze week en per trainingsdag welke training er klaarstaat (training 1 leren en verbeteren, training 2 toepassen en beslissen).
* Met Naar het hoofddoel lees je eerst het leerdoel in vijf stappen: spelprincipe, wat je spelers moeten kunnen, de vaardigheden met hoever je team is, de oefeningen en je training.
* Vink de oefeningen aan die je wilt doen en maak de training van die dag in één keer; daarna pas je hem nog aan onder Trainingen.
* Een voorbeeldtraining overnemen neemt nu ook echt de opbouw en de oefeningen mee.

= 1.7.0 =
* Oefeningen eenvoudiger: Opstelling, Makkelijker en Moeilijker zijn eigen velden, de Als-dan-regels staan als Decision-making accent en de oefening bewerken gaat in vier stappen (Naam, Uitvoering, Kenmerken, Diagrammen). De fase per leeftijd volgt vanzelf uit de leerlijn. De oefenkaart is weg; afdrukken gaat via PDF / afdrukken.
* Leerlijn 4.3: nagelopen teksten bij de leerdoelen, Als-dan-regels als één zin, en Postpositie innemen vanaf U16.
* Leerlijnen: per leerdoel alle fasen van de vaardigheden (bijv. A/V), een leeraccent per leeftijd en het label "nieuw" bij vaardigheden die bij die leeftijd beginnen.
* Vaste termen bijgewerkt (ballhandler, boxed uit, half veld, gap), de startpakket-oefeningen in de nieuwe vorm, en een importbestand mag nu tot 1000 oefeningen hebben.

= 1.6.3 =
* Oefeningen resetten (tijdelijk, om te testen) haalt nu alle oefeningen uit de oefeningenbank, niet alleen de startpakket-oefeningen. Oefeningen die coaches zelf hebben gemaakt, blijven staan.

= 1.6.2 =
* Startpakket-oefeningen: waar de speler moet kiezen, staat de keuze nu als "Als …, dan: …" bovenaan Waar let je op? (zoals in het Masterplan).
* Tijdelijk, om te testen: knop Oefeningen resetten bij de startpakket-oefeningen. Daarmee haal je ze uit de oefeningenbank en voeg je de nieuwste versie opnieuw toe.

= 1.6.1 =
* Tags van oefeningen hebben nu één schrijfwijze: bijvoorbeeld screens wordt Screen, lay-up wordt Lay-ups en box-out wordt Uitboxen. Bestaande oefeningen worden bij het bijwerken omgezet; nieuwe en geïmporteerde oefeningen krijgen het vanzelf.
* De ontwikkelaar van de plugin heet nu INCITE.

= 1.6.0 =
* Seizoensplanning per team: geef een leerdoel per blok een rol (Accent, Doorlopend of Herhaling) en zie per blok wat je spelers moeten laten zien in elk spelmoment.
* Wedstrijdkaart en coachkaart per blok (één A4), een voorbeeldtraining op je zaaltijd, blokevaluatie per leerdoel en een overdracht voor de volgende trainer.

= 1.5.0 =
* De nieuwe leerlijn (versie 4.2): 17 thema's, 37 leerdoelen en 191 vaardigheden, met spelprincipes en per leeftijd de fase.
* Leerlijn heeft vijf weergaven: Leerdoelen, Met vaardigheden, Per fase, Per spelprincipe en Alle leeftijden. Hij opent bij de leeftijd van je team.
* Bij een leerdoel zie je de vaardigheden met uitleg en de oefeningen per fase (aanleren, toepassen, verbeteren); een oefening opent in de leerlijn zelf.
* 538 nieuwe oefeningen bij de leerlijn in de oefeningenbank, met tekeningen en oefenkaart.
* Voor de redactie: Leerlijn beheren in de app (concept, publiceren, versies terugzetten, uitleg en beelden per vaardigheid).

= 1.4.0 =
* Oefenkaart: één A4 per oefening voor in de zaal, met QR-code, leerdoel, fase per leeftijd en makkelijker/moeilijker. Knop bij de oefening en "Oefenkaarten" bij een training.
* Oefeningen: vaste tag "Small sided game" met de knop "Alleen spelvormen", en bij "Toegevoegd" een periode van/t/m.
* Video's: transcript (ook uit een .srt- of .vtt-bestand) en samenvatting; Claude kan de samenvatting maken; zoeken op wat er in de video gezegd wordt.
* Afdrukken zonder kop en voet van de browser, altijd met logo en paginanummer.
* Terug brengt je naar waar je vandaan kwam; filters in Oefeningen blijven staan.
* Claude gebruikt het nieuwe model en geeft fouten in gewone taal; meer vaste basketbaltermen (transitie, fast break, pivotvoet).

= 1.3.0 =
* Diagram afspelen: met de knop Afspelen onder een diagram zie je de oefening bewegen. De lijnen komen één voor één in beeld, spelers en bal bewegen mee, en verdedigers en aanvallers zonder eigen lijn spelen vanzelf mee.
* Video's: een video kan nu bij meerdere vaardigheden horen, je kunt filteren op vaardigheid en "Waar let je op" kan opmaak hebben.
* Video aan training toevoegen: kies vanaf welk moment je de video wilt zien (bijvoorbeeld 2:30 of een hoofdstuk). De link in de training en de knop Video bekijken in de zaalversie starten de video op dat moment.
* Links in vrije onderdelen van een training zijn nu klikbaar.
* Spelerslink van het playbook: de spelers en hun nummers staan weer in de tekeningen, en plays zonder tekening krijgen die vanzelf zodra je Playbooks opent.
* "Beoogd leereffect" heet nu "Leerdoel", en in de teksten staat "maakt een drive" in plaats van "drijft".

= 1.2.2 =
* Diagram vergroten (klik op een diagram): de tekst bij het diagram staat nu groot en goed leesbaar naast het diagram, met erboven welk diagram het is. Op een telefoon staat de tekst onder het diagram en de pijltjes onderaan.

= 1.2.1 =
* Oefening bekijken: het beoogd leereffect staat nu onder het doel in plaats van ernaast.
* Diagrammen beter leesbaar: tekst in een diagram en de nummers van spelers zijn groter, met een witte rand zodat ze ook op lijnen goed te lezen zijn. Het bijschrift onder een diagram is groter en donkerder.

= 1.2.0 =
* Nieuw: Video's (menu Coachen). Coaches plaatsen video's van YouTube of Vimeo per onderwerp, met leeftijden, een vaardigheid, waar je op let en hoofdstukken met tijden. Je kiest of alle coaches de video zien of alleen jij.
* Bij een video stel je vragen en reageer je; met Toevoegen aan training zet je de video met link en aandachtspunten in een van je trainingen. De video speelt pas af als je op afspelen klikt (YouTube zonder cookies).
* De redactie (sitebeheerder) plaatst video's voor alle coaches en licht video's uit; die staan groot bovenaan.

= 1.1.0 =
* Diagrammen in kleur: geef spelers, lijnen, tekst, pionnen en andere objecten een kleur (blauw, rood, oranje, groen, paars of grijs). Kleuren per soort kleurt alles in één klik; Kleuren weghalen zet het terug.
* Vaardigheden als onderdeel: een vaardigheid kan onder een andere vallen, zoals een vaardigheid van onlinebasketballcoach.nl onder haar Masterplan-techniek. In de bibliotheek staan de onderdelen ingeklapt onder hun techniek; bestaande bibliotheken krijgen de indeling bij deze update. Een geïmporteerde vaardigheid die je niet hebt, koppelt aan de techniek waar ze onder valt.
* Oefening bewerken in tabbladen (Naam en doel, Uitvoering, Kenmerken, Diagrammen), met keuzelijsten voor vaardigheden en delen. Oefening bekijken: doel en beoogd leereffect bovenaan, de diagrammen in een slider.
* Oefeningen selecteren en exporteren: vink oefeningen aan en kies Selectie exporteren.
* Leerlijn bij een oefening: het automatische voorstel rekent mee terwijl je vaardigheden en leeftijden kiest.
* Oefeningen uit pdf: Organisatie komt onder Opstelling, elke Uitvoering onder Zo gaat het, ook onder de tekening. Copyrightregels en paginanummers van de bladen vallen weg, ook in oefeningen die al geïmporteerd waren. Op een Nederlandse site wordt een Engelse oefening direct vertaald (met Claude).
* Termen volgens het woordenboek: Dish-pass in plaats van dump-off pass, finishen / de finish in plaats van afwerken / afwerking; bestaande teksten zijn bijgewerkt.
* Vaardigheid bewerken: de beschrijving heeft een volledige opmaakbalk (kop, subkop, tekst, vet, cursief, lijsten, citaat, link en tabel).

= 1.0.0 =
* Eerste versie.
