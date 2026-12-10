<?php if (!empty($is_logged_in)): ?>
    <div style="text-align: center; margin-bottom: 25px;">
        <button type="button" data-on-click="showTutorialModal" style="padding: 10px 10px; font-weight: bold;">
            <?= Messages::wrap_emojis("📜 Einführung & Tutorial erneut anzeigen") ?>
        </button>
    </div>
<?php endif; ?>

<div style="text-align: left;">
    <ul style="padding-left: 25px;">
        <li><a href="#faq-was-ist-magic-empires">Was ist Magic Empires?</a></li>
        <li><a href="#faq-kostet-das-spiel-etwas">Kostet das Spiel etwas?</a></li>
        <li><a href="#faq-werden-die-spielstaende-zurueckgesetzt">Werden die Spielstände zurückgesetzt?</a></li>
        <li><a href="#faq-wie-versende-ich-eine-nachricht">Wie versende ich eine Nachricht?</a></li>
        <li><a href="#faq-rohstoff-ertraege">Wie steigere ich meine Rohstoff-Erträge?</a></li>
        <li><a href="#faq-handel">Wie betreibe ich Handel?</a></li>
        <li><a href="#faq-dorfzentrum">Wozu dient das Dorfzentrum?</a></li>
        <li><a href="#faq-gebaeude-stufen">Wieviele Stufen können ausgebaut werden?</a></li>
        <li><a href="#faq-keine-dorfbewohner">Warum habe ich keine Dorfbewohner mehr?</a></li>
        <li><a href="#faq-lager-voll">Mein Lager ist voll, was nun?</a></li>
        <li><a href="#faq-ressourcen-karte">Gibt es noch andere Möglichkeiten, um an Ressourcen zu kommen?</a></li>
        <li><a href="#faq-muenzen">Wozu dienen Münzen und wie erhalte ich sie?</a></li>
        <li><a href="#faq-feldtypen-ertraege">Wie erfahre ich die Erträge der Feldtypen auf der Karte?</a></li>
        <li><a href="#faq-erzminen">Was sind Erzminen?</a></li>
        <li><a href="#faq-abbau-geschwindigkeit">Wie berechnet sich die Abbau-Geschwindigkeit?</a></li>
        <li><a href="#faq-arbeitspunkte-minen">Welche Arbeitspunkte werden pro Minen-Stufe benötigt?</a></li>
        <li><a href="#faq-mine-uebernommen">Was passiert, wenn eine Mine von einer anderen Gilde übernommen
                wird?</a></li>
        <li><a href="#faq-kampfsystem-detail">Wie funktioniert das Kampfsystem im Detail?</a></li>
        <li><a href="#faq-noob-schutz">Was ist der Noob-Schutz?</a></li>
        <li><a href="#faq-neues-koenigreich">Wie gründe ich ein neues Königreich?</a></li>
        <li><a href="#faq-koenigreich-erobern">Wie erobere ich ein Königreich?</a></li>
        <li><a href="#faq-mauer">Was bewirkt die Mauer?</a></li>
        <li><a href="#faq-kaempfe">Wie funktionieren Kämpfe?</a></li>
        <li><a href="#faq-truppen-aufwerten">Kann ich bestehende Truppen aufwerten?</a></li>
        <li><a href="#faq-truppen-upgrade">Was bringt mir ein Truppen-Upgrade?</a></li>
        <li><a href="#faq-gilde-gruenden">Wie gründe ich eine Gilde?</a></li>
        <li><a href="#faq-gilden-vorteile">Welche Vorteile bietet eine Gilde?</a></li>
        <li><a href="#faq-gilden-raenge">Welche Gildenränge gibt es und was bedeuten sie?</a></li>
        <li><a href="#faq-gilden-forschungen">Wie funktionieren Gilden-Forschungen?</a></li>
        <li><a href="#faq-gilden-schatzkammer">Was ist die Gilden-Schatzkammer?</a></li>
        <li><a href="#faq-verbuendete-unterstuetzen">Wie kann ich Verbündete unterstützen?</a></li>
        <li><a href="#faq-gilde-verlassen">Was passiert, wenn ich eine Gilde verlasse?</a></li>
        <li><a href="#faq-gildenfestung">Was ist eine Gildenfestung und wie wird sie gebaut?</a></li>
        <li><a href="#faq-gildenfestung-ausbau">Wie funktionieren Ausbau und Produktion der Gildenfestung?</a></li>
        <li><a href="#faq-welt-events">Wann finden Welt-Events statt?</a></li>
        <li><a href="#faq-truppen-events">Muss ich Angst um meine Truppen haben?</a></li>
        <li><a href="#faq-event-belohnungen">Wonach richten sich die Belohnungen?</a></li>
        <li><a href="#faq-arena-ablauf">Wie funktioniert die Arena?</a></li>
        <li><a href="#faq-arena-saison">Wann endet eine Arena-Saison?</a></li>
        <li><a href="#faq-arena-belohnungen">Welche Arena-Belohnungen gibt es?</a></li>
    </ul>
</div>

<div class="box-container" style="margin-bottom: 20px;">
    <div class="box-header">Allgemeine Fragen</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-was-ist-magic-empires"><b>Was ist Magic Empires?</b>
                </td>
                <td>Magic Empires ist ein klassisches Aufbau-Strategiespiel im Browser. Du schlüpfst in die Rolle eines
                    Herrschers, errichtest Gebäude, erforschst Technologien und misst dich mit anderen Spielern auf
                    einer riesigen Weltkarte.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-kostet-das-spiel-etwas"><b>Kostet das Spiel etwas?</b></td>
                <td>Nein. Magic Empires ist grundlegend kostenlos spielbar. Das Projekt wird durch
                    freiwillige Spenden getragen.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-werden-die-spielstaende-zurueckgesetzt"><b>Werden die Spielstände
                        zurückgesetzt?</b></td>
                <td>Das Spiel ist auf Langzeit ausgelegt. Sollte es dennoch zu einem Reset kommen (z.B. nach einer
                    Beta-Phase), wird dies rechtzeitig in den News bekannt gegeben.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-wie-versende-ich-eine-nachricht"><b>Wie versende ich eine Nachricht?</b>
                </td>
                <td>Du kannst Spielern direkt über die Rangliste oder das Info-Overlay auf der Karte eine Nachricht
                    schicken. Alternativ wählst du im Menü "Nachrichten" und suchst den Namen aus der Spielerliste aus.
                </td>
            </tr>
        </table>
    </div>
</div>
<div class="box-container" style="margin-bottom: 20px;">
    <div class="box-header">Wirtschaft & Gebäude</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-rohstoff-ertraege"><b>Wie steigere ich meine
                        Rohstoff-Erträge?</b></td>
                <td>Deine Erträge hängen von der Stufe deiner Produktionsgebäude (Mühle, Sägewerk, Steinbruch, Goldmine)
                    ab. Zudem kannst du in der Universität Forschungen betreiben, die deine Produktion dauerhaft
                    erhöhen.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-handel"><b>Wie betreibe ich Handel?</b></td>
                <td>Du benötigst einen <b>Marktplatz</b>. Dort kannst du eigene Angebote einstellen oder die anderer
                    Spieler annehmen. Deine Karawanen transportieren die Waren dann automatisch zum Ziel.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-dorfzentrum"><b>Wozu dient das Dorfzentrum?</b></td>
                <td>Das Dorfzentrum ist das Herz deines Reiches. Die Stufe deines Dorfzentrums limitiert die maximale
                    Stufe aller anderen Gebäude. Möchtest du also ein Gebäude auf Stufe 5 ausbauen, muss dein
                    Dorfzentrum ebenfalls mindestens Stufe 5 sein (ausgenommen von dieser Regel ist das Lager - dieses
                    kann immer eine Stufe höher als das aktuelle Dorfzentrum ausgebaut werden). Außerdem schaltet es
                    unter anderem weitere Gebäude
                    frei (siehe <a href="techtree.php">Techtree</a>).
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gebaeude-stufen"><b>Wieviele Stufen können ausgebaut werden?</b></td>
                <td>Die meisten Gebäude können bis <b>Stufe <?= MAX_BUILDING_LEVEL ?></b> ausgebaut werden. Forschungen
                    in
                    der Universität oder der
                    Schmiede haben unterschiedliche Maximalstufen, welche du im Techtree einsehen kannst.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-keine-dorfbewohner"><b>Warum habe ich keine Dorfbewohner mehr?</b></td>
                <td>Jede Einheit benötigt Arbeitskraft. Baue dein <b>Anwesen</b> aus, um das
                    Bevölkerungslimit zu erhöhen und die Geburtenrate zu steigern. Ansonsten warte bis der nächste
                    Ressourcen-Zuwachs (jede Stunde) kommt.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-lager-voll"><b>Mein Lager ist voll, was nun?</b></td>
                <td>Überschüssige Rohstoffe gehen verloren. Baue dein <b>Lager</b> aus, um die Kapazität zu erhöhen,
                    oder investiere Rohstoffe in Truppen und Forschung. Das Lager schützt zudem einen Teil deiner
                    Vorräte vor Plünderungen.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-ressourcen-karte"><b>Gibt es noch andere Möglichkeiten, um an Ressourcen
                        zu kommen?</b></td>
                <td><b>Ja!</b> Auf der Karte sind bestimmte Kacheln mit einem Diamanten-Symbol versehen. Hier befinden
                    sich plünderbare Lager. Mit <b>Räubern</b> können diese Lager geplündert werden, wobei jedes Lager
                    unterschiedliche Ressourcen besitzt. Aber Achtung: Während eines Raubzugs kann es vorkommen, dass
                    deine Räuber durch lauernde Diebe in den Hinterhalt geraten... Desweiteren geben auch gesäuberte
                    Monstercamps Ressourcen!
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-muenzen"><b>Wozu dienen Münzen und wie erhalte ich sie?</b></td>
                <td>
                    Münzen dienen zum Aktivieren von <b>Produktions-Boosts</b> in Rohstoffgebäuden sowie zur Deckung von
                    <b>Marktplatz-Gebühren</b>.<br><br>
                    Du erhältst Münzen durch:
                    <ul style="margin: 5px 0 0; padding-left: 20px;">
                        <li>Stündlichen automatischen Zuwachs</li>
                        <li>Das Säubern von Monstercamps</li>
                        <li>Schadensstufen bei Welt-Events</li>
                        <li>Das Einlösen freigeschalteter Errungenschaften</li>
                        <li>Saison-Belohnungen in der Arena</li>
                    </ul>
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-feldtypen-ertraege"><b>Wie erfahre ich die Erträge der Feldtypen auf der
                        Karte?</b></td>
                <td>Du kannst auf der Weltkarte in der oberen Legende einfach mit der Maus über die jeweiligen Feldtypen
                    (<b>Hochland</b>, <b>Wald</b>, <b>Wüste</b>, <b>Küste</b> oder <b>Gebirge</b>) fahren oder sie
                    auf dem Smartphone antippen. Es öffnet sich ein Info-Fenster, das dir den genauen Marschzeit-Faktor
                    sowie die Erträge für Nahrung, Holz, Stein und Gold pro Stunde anzeigt.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-erzminen"><b>Was sind Erzminen?</b></td>
                <td>Erzminen sind spezielle Ressourcen-Kacheln auf der Weltkarte, in denen du seltene Spezial-Erze
                    (Kohle, Eisen, Saphir, Diamant) für deine Gilden-Schatzkammer abbauen kannst.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-abbau-geschwindigkeit"><b>Wie berechnet sich die
                        Abbau-Geschwindigkeit?</b></td>
                <td>Die Geschwindigkeit basiert auf dem Gesamt-Angriffswert aller in der Mine stationierten
                    Truppen. Jede Einheit erzeugt Arbeitspunkte (zu sehen im Techtree). Je stärker und größer die
                    Armee, desto schneller ist die Mine leergeräumt!
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-arbeitspunkte-minen"><b>Welche Arbeitspunkte werden pro Minen-Stufe
                        benötigt?</b></td>
                <td>
                    <?php
                    for ($i = 1; $i < count(MINE_WORK_BY_LEVEL) + 1; $i++) {
                        echo "• <b>Stufe " . ($i) . ":</b> " . fnum(MINE_WORK_BY_LEVEL[$i], true) . " Arbeitspunkte<br>";
                    }
                    ?>
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-mine-uebernommen"><b>Was passiert, wenn eine Mine von einer anderen
                        Gilde übernommen wird?</b>
                </td>
                <td>Wenn eine feindliche Gilde eine stärkere Armee in eine von dir besetzte Mine schickt, verlierst du
                    zwar <b>keine Truppen</b>, aber die feindliche Gilde übernimmt die Mine und führt den Abbau ab
                    diesem Moment für sich fort. Deine Truppen treten dann automatisch den Heimweg an.
                </td>
            </tr>
        </table>
    </div>
</div>
<div class="box-container">
    <div class="box-header">Militär & Expansion</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%; vertical-align: top;" id="faq-kampfsystem-detail"><b>Wie
                        funktioniert das Kampfsystem im
                        Detail?</b></td>
                <td>
                    Kämpfe finden in Echtzeit exakt in der Sekunde des Eintreffens am Zielort statt. Die Berechnung
                    erfolgt nach folgenden Regeln:
                    <br><br>
                    <b>1. Vorbereitung & Modifikatoren:</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li>Jede Einheit besitzt Basis-Angriffs- und Verteidigungswerte.</li>
                        <li><b>Schmiede-Upgrades:</b> Verbessern die Basiswerte jeder Gattung dauerhaft.
                        </li>
                        <li><b>Schrein der Ahnen (Kriegsgott):</b> Erhöht den gesamten Angriffswert der Armee um einen
                            prozentualen Bonus.
                        </li>
                    </ul>
                    <?php
                    $rps_target_focus = RPS_TARGET_FOCUS * 100;
                    $rps_target_focus_remainder = (100 - $rps_target_focus);
                    ?>
                    <b>2. Schere-Stein-Papier & Zielpriorisierung (<?= $rps_target_focus ?>
                        /<?= $rps_target_focus_remainder ?>-Regel):</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li><b>Infanterie</b> fokussiert <b>Kavallerie</b></li>
                        <li><b>Kavallerie</b> fokussiert <b>Fernkampf</b></li>
                        <li><b>Fernkampf</b> fokussiert <b>Infanterie</b></li>
                        <li><i>Fokus-Schaden:</i> Jede Gattung richtet <b><?= $rps_target_focus ?>%</b> ihres Schadens
                            gezielt auf ihr
                            Konter-Ziel an (mit <b>+<?= (RPS_BONUS * 100) ?>% Bonus</b>). Die restlichen
                            <b><?= $rps_target_focus_remainder ?>%</b>
                            treffen als Streuschaden die gesamte feindliche Armee. Ist die Zielgruppe restlos
                            vernichtet, fließt der Überschussschaden automatisch in den Streuschaden über.
                        </li>
                    </ul>
                    <b>3. Stadtmauer, Gegenwehr & Rammböcke:</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li><b>Defensiv-Bonus:</b> Eine intakte Mauer spendiert zusätzliche Verteidigung.
                        </li>
                        <li><b>Schadensabsorption:</b> Die Mauer schluckt einen festen Betrag des ankommenden Schadens,
                            bevor die Verteidiger getroffen werden.
                        </li>
                        <li><b>Gegenwehr:</b> <?= (WALL_COUNTER_DAMAGE_FACTOR * 100) ?>% des Mauer-Verteidigungswertes
                            werden als Gegenschlag direkt auf die
                            Angreifer zurückgeworfen.
                        </li>
                        <li><b>Mauerschaden:</b> Normale Truppen können
                            maximal <?= (WALL_MAX_NORMAL_DAMAGE_PERCENT * 100) ?>% Mauerschaden pro Angriff anrichten.
                            Für echte Zerstörung werden <b>Rammböcke</b> benötigt.
                        </li>
                    </ul>
                    <b>4. Verlustberechnung & Rüstungseffekt:</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li>Beide Seiten schlagen simultan zu. Die Verluste berechnen sich aus dem Verhältnis des
                            gegnerischen Angriffspools zum Verteidigungspool der jeweiligen Gattung.
                        </li>
                        <li><b>Rüstungs-Dämpfung:</b> Einheiten mit hoher Rüstung (z. B. Paladine oder Kürassiere)
                            erleiden prozentual deutlich geringere Verluste als leicht gerüstete Einheiten (z. B.
                            Milizen), welche als natürliches Schutzschild dienen.
                        </li>
                        <li>Im <b>PvP</b> beträgt der Tödlichkeitsfaktor <?= LETHALITY_PVP ?> (Truppen halten mehr
                            Schaden aus als ihren reinen DEF-Wert).
                        </li>
                        <li>Im <b>PvE</b> beträgt der Faktor <?= LETHALITY_PVE ?> mit zusätzlicher Dämpfung bei großer
                            Übermacht gegen Monster.
                        </li>
                    </ul>
                    <b>5. Gilden-Verstärkung:</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li>Unterstützungstruppen von Gildenmitgliedern kämpfen gleichberechtigt in der
                            Verteidigungslinie. Verluste werden prozentual gleichmäßig auf den Besitzer und alle
                            anwesenden Unterstützer aufgeteilt.
                        </li>
                    </ul>
                    <b>6. Nach dem Kampf (Beute & Eroberung):</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li><b>Diebe:</b> Sollten Diebe überleben, stehlen sie ungeschützte
                            Ressourcen. Diebe können auch unabhängig eines normalen Kampfes zum Stehlen von Ressourcen
                            losgeschickt werden, sofern der Trupp nur aus Dieben besteht.
                        </li>
                        <li><b>Eroberer:</b> Besiegt die Angriffsarmee alle Verteidiger restlos und führt einen <i>Eroberer</i>
                            mit, besteht eine Chance, das Königreich
                            einzunehmen. Bei Erfolg opfert sich ein Eroberer.
                        </li>
                        <li><b>Späher:</b> Überleben Späher im Gefecht, bringen sie unabhängig vom Kampfausgang
                            Spionageberichte über das gegnerische Dorf mit nach Hause.
                        </li>
                    </ul>
                    <b>7. Kampfberichte & Sichtbarkeit (Nebel des Krieges):</b>
                    <ul style="margin: 5px 0 10px 0; padding-left: 20px;">
                        <li><b>Totale Niederlage:</b> Werden alle angreifenden Einheiten restlos vernichtet, kehrt
                            niemand lebend zurück, um Bericht zu erstatten – die feindlichen Verteidigungstruppen
                            bleiben im Kampfbericht komplett verborgen.
                        </li>
                        <li><b>Teilweise Einsicht:</b> Überleben Teile deiner Angriffsarmee gegen eine große Übermacht
                            des Verteidigers, zeigt der Kampfbericht auf gegnerischer Seite nur den Teil der feindlichen
                            Truppen an, mit dem deine Einheiten tatsächlich im direkten Gefecht standen. Um die gesamte
                            Garnison eines Gegners vorab gefahrlos aufzudecken, sollten <b>Späher</b> eingesetzt werden.
                        </li>
                    </ul>
                </td>
            </tr>
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-noob-schutz"><b>Was ist der Noob-Schutz?</b></td>
                <td>Um faire Bedingungen zu schaffen, können Spieler mit sehr hohem Punktestand keine Anfänger
                    angreifen. Das Gleiche gilt auch andersrum: Spieler mit sehr niedrigem Punktestand können Spieler
                    mit
                    höherem Punktestand nicht angreifen. Die Punkte-Differenz darf einen gewissen Faktor nicht
                    überschreiten (derzeit <b><?= NOOB_PROTECTION_MULT * 100 ?>%</b>).
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-neues-koenigreich"><b>Wie gründe ich ein neues Königreich?</b></td>
                <td>Du benötigst einen <b>Siedlungskarren</b> (aus der Kaserne) und musst diesen zu einem leeren Feld
                    auf der Karte schicken. Beachte, dass die Gründung fehlschlagen kann – je mehr Siedlungskarren du
                    schickst, desto höher ist die Erfolgschance.
                    Zu Beginn kannst du maximal <b><?= BASE_SETTLEMENT_LIMIT ?> Siedlungen</b> gründen. Um dein Reich
                    darüber hinaus zu erweitern, benötigst du in der Universität deines Haupt-Königreichs die Forschung
                    <b>Imperium</b>. Jede Ausbaustufe schaltet einen weiteren Gründungs-Slot frei – bis zum globalen
                    Maximum von <b><?= GLOBAL_SETTLEMENT_MAX ?> gegründeten Siedlungen</b>.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-koenigreich-erobern"><b>Wie erobere ich ein Königreich?</b></td>
                <td>Um ein anderes Königreich zu übernehmen, musst du einen <b>Eroberer</b> mitschicken. Du musst
                    den Kampf gewinnen und die Verteidigung des Gegners zerschlagen. Bei Erfolg opfert sich der Eroberer
                    und das Dorf gehört dir. Je mehr Eroberer du mitschickst, desto höher die Erfolgschance.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-mauer"><b>Was bewirkt die Mauer?</b></td>
                <td>Die Mauer gibt deinen stationierten Truppen einen massiven Verteidigungsbonus. Eine beschädigte
                    Mauer kann im Mauer-Menü mit Stein repariert werden. Sinkt die Haltbarkeit auf 0, entfällt der
                    Bonus.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-kaempfe"><b>Wie funktionieren Kämpfe?</b></td>
                <td>Kämpfe basieren auf einem Schere-Stein-Papier-Prinzip zwischen Infanterie, Kavallerie und
                    Bogenschützen. Nutze den <b>War Simulator</b> im Menü, um verschiedene Szenarien durchzurechnen,
                    bevor du deine Truppen in die Schlacht schickst!
                </td>
            </tr>
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-truppen-aufwerten"><b>Kann ich bestehende Truppen
                        aufwerten?</b></td>
                <td>Ja! In der Kaserne kannst du Einheiten in stärkere Ränge derselben Kategorie umwandeln (z.B. Miliz
                    zu Schwertkämpfer). Wähle dazu einfach die Ziel-Einheit im Dropdown-Menü bei der entsprechenden
                    Truppe aus.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-truppen-upgrade"><b>Was bringt mir ein Truppen-Upgrade?</b></td>
                <td>Ein Upgrade kostet dich nur die <b>Differenz</b> der Ressourcenkosten. Es ist der effizienteste Weg,
                    deine Armee zu modernisieren, ohne dein Truppenlimit mit schwachen Einheiten zu belasten. Zudem
                    behältst du so deine militärische Schlagkraft bei minimalem Ressourcenaufwand.
                </td>
            </tr>
        </table>
    </div>
</div>
<div class="box-container" style="margin-bottom: 20px;">
    <div class="box-header">Gilden & Bündnisse</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-gilde-gruenden"><b>Wie gründe ich eine Gilde?</b>
                </td>
                <td>Du benötigst in deinem Haupt-Königreich eine <b>Botschaft</b>. Anschließend kannst du im
                    Menü unter „Gilde“ einen Namen, ein Kürzel (Tag) und ein optionales Motto festlegen.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gilden-vorteile"><b>Welche Vorteile bietet eine Gilde?</b></td>
                <td>Als Gildenmitglied erhältst du Zugriff auf den internen <b>Gilden-Chat</b>, gemeinsame <b>Gildenforschungen</b>
                    (die globale Boni für alle Mitglieder freischalten), eine gemeinsame <b>Schatzkammer</b> sowie die
                    Möglichkeit, Verbündeten <b>militärische Unterstützung</b> ins Dorf zu stellen.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" style="vertical-align: top;" id="faq-gilden-raenge"><b>Welche Gildenränge gibt
                        es und was bedeuten sie?</b></td>
                <td>
                    Die Gilde besitzt eine 5-stufige Rangordnung mit folgenden Berechtigungen:
                    <br><br>
                    <b style="color: var(--link-color);">1. Leader:</b>
                    <ul style="margin: 4px 0 8px; padding-left: 20px;">
                        <li>Volle Kontrolle über alle Gilden-Funktionen.</li>
                        <li>Kann Wappen, Name, Tag, Motto und Mindestpunkte ändern.</li>
                        <li>Kann jedes Mitglied befördern, degradieren oder kicken.</li>
                        <li>Kann Forschungsprojekte starten und auch nach begonnenen Spenden abbrechen.</li>
                        <li>Kann beliebige Chat-Nachrichten im Gilden-Chat löschen und die Gilde übertragen/auflösen.
                        </li>
                    </ul>
                    <b style="color: #ff4840;">2. Ratgeber:</b>
                    <ul style="margin: 4px 0 8px; padding-left: 20px;">
                        <li>Rechte Hand der Gildenleitung.</li>
                        <li>Kann Wappen, Profil und Motto bearbeiten.</li>
                        <li>Kann Forschungsprojekte markieren (und abbrechen, solange noch keine Spenden getätigt
                            wurden).
                        </li>
                        <li>Kann neue Mitglieder einladen und offene Einladungen zurückziehen.</li>
                        <li>Kann Ränge unterhalb des Ratgebers verwalten und Mitglieder kicken.</li>
                        <li>Kann fremde Nachrichten im Gilden-Chat moderieren/löschen.</li>
                    </ul>
                    <b style="color: #3498db;">3. Diplomat:</b>
                    <ul style="margin: 4px 0 8px; padding-left: 20px;">
                        <li>Repräsentiert die Gilde nach außen.</li>
                        <li>Kann andere Herrscher in die Gilde einladen und eigene Einladungen verwalten.</li>
                    </ul>
                    <b style="color: #2ecc71;">4. Anwerber:</b>
                    <ul style="margin: 4px 0 8px; padding-left: 20px;">
                        <li>Zuständig für das Anwerben neuer Spieler.</li>
                        <li>Kann Spieler zur Gilde einladen und eigene Einladungen zurückziehen.</li>
                    </ul>
                    <b style="color: #fff;">5. Mitglied:</b>
                    <ul style="margin: 4px 0 0; padding-left: 20px;">
                        <li>Standardrang für alle Gildenmitglieder.</li>
                        <li>Zugriff auf den Gilden-Chat, Teilnahme an Gildenforschungen, Erzminen-Abbau und gegenseitige
                            Truppenunterstützung.
                        </li>
                    </ul>
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gilden-forschungen"><b>Wie funktionieren Gilden-Forschungen?</b></td>
                <td>Die Gildenführung kann ein Forschungsprojekt ausrufen. Alle Mitglieder können Rohstoffe spenden, um
                    den Bau voranzutreiben. Sobald das Ziel erreicht ist, startet die Forschung und die Boni (z. B. mehr
                    Lagerplatz, schnellere Truppenmärsche, mehr Event-Gold) gelten dauerhaft für die gesamte Gilde.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gilden-schatzkammer"><b>Was ist die Gilden-Schatzkammer?</b></td>
                <td>In der Schatzkammer werden seltene Spezial-Erze (Kohle, Eisen, Saphir und Diamant) gelagert, die
                    deine Truppen beim Schürfen in <b>Erzminen</b> erbeuten. Diese Erze werden benötigt, um höhere
                    Gilden-Technologien freizuschalten.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-verbuendete-unterstuetzen"><b>Wie kann ich Verbündete unterstützen?</b>
                </td>
                <td>Wähle auf der Karte das Königreich eines Gildenmitglieds an und sende Truppen mit dem Befehl <b>„Unterstützen“</b>.
                    Deine Einheiten verteidigen fortan das befreundete Dorf gegen Angreifer und können jederzeit über
                    deine eigene Kaserne zurückgerufen werden.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gilde-verlassen"><b>Was passiert, wenn ich eine Gilde verlasse?</b></td>
                <td>Deine stationierten Unterstützungstruppen bei Gildenmitgliedern treten sofort den Rückmarsch in
                    deine
                    Kaserne an. Nach dem Verlassen gilt eine <b>Sperrfrist von <?= (GUILD_JOIN_COOLDOWN / 3600) ?>
                        Stunden</b>, bevor du einer neuen
                    Gilde beitreten oder eine gründen kannst.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gildenfestung"><b>Was ist eine Gildenfestung und wie wird sie
                        gebaut?</b></td>
                <td>
                    Jede Gilde kann eine eigene <b>Gildenfestung</b> auf einem freien <b>2×2-Gebiet</b> der Weltkarte
                    errichten.
                    Leader und Ratgeber wählen dazu im Gilden-Tab „Festung“ einen freien Standort aus.
                    Anschließend entsenden alle Gildenmitglieder normale Kampfeinheiten (Infanterie, Kavallerie,
                    Schützen) zur Baustelle – je stärker die entsandten Truppen, desto schneller wird die Festung
                    fertiggestellt.
                    Die Festung bietet Platz für bis zu <b><?= fnum(FORTRESS_MAX_TROOPS_BASE, true) ?></b> stationierte
                    Gilden-Truppen, die nach Abschluss als Garnison verbleiben und jederzeit wieder in ihr
                    Ursprungs-Königreich zurückgerufen werden können. Die Platzierung erfordert Spezialerze aus der
                    Gilden-Schatzkammer. Eine laufende Baustelle kann durch Leader oder Ratgeber abgebrochen und eine
                    fertige Festung durch den Leader abgerissen werden (stationierte Truppen kehren dabei automatisch
                    heim).
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-gildenfestung-ausbau"><b>Wie funktionieren Ausbau und Produktion der
                        Gildenfestung?</b></td>
                <td>
                    Nach der Fertigstellung kann die Festung durch <b>Leader und Ratgeber</b> wie ein eigenes Königreich
                    ausgebaut werden (Gebäude, Universität, Schmiede, Kaserne, Mauer und Schrein – ausgenommen sind u.
                    a. Botschaft, Imperium, Alchemielabor, Plünderungstaktik und Spezialeinheiten wie Eroberer oder
                    Gründungskarren).
                    Die Kosten betragen das <b><?= FORTRESS_COST_MULTIPLIER ?>-Fache</b> eines normalen Königreichs,
                    dafür bietet die Festungs-Kaserne Zugang zu besonders starken <b>Festungs-Elite-Einheiten</b> für
                    jede Truppengattung.
                    Die Basis-Rohstofferträge berechnen sich aus dem Durchschnitt der 4 darunterliegenden Geländefelder.
                    Die Festungsmauer besitzt deutlich mehr Haltbarkeit
                    (<?= fnum(FORTRESS_WALL_HP_PER_LEVEL, true) ?> HP pro Stufe) als eine reguläre Dorfmauer.
                </td>
            </tr>
        </table>
    </div>
</div>
<div class="box-container" style="margin-bottom: 20px;">
    <div class="box-header">Welt-Events</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-welt-events"><b>Wann finden Welt-Events statt?</b>
                </td>
                <td>Jeden <b>Dienstag</b> und <b>Freitag</b> um <b>16:00 Uhr</b> öffnen sich die Siegel im Zentrum der
                    Karte [50:50]. Ein Event dauert in der Regel 24 Stunden.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-truppen-events"><b>Muss ich Angst um meine Truppen haben?</b></td>
                <td><b>Nein!</b> Im Auge des Sturms herrscht ein besonderer Schutzzauber. Alle Truppen, die zum Event
                    entsandt werden, kehren nach dem Kampf garantiert und ohne Verluste in dein Königreich zurück.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-event-belohnungen"><b>Wonach richten sich die Belohnungen?</b></td>
                <td>Die Beute ist fair und skaliert mit deinem Fortschritt. Je höher der Durchschnitt deiner
                    Gebäude-Stufen und dein Dorfzentrum sind, desto massiver fallen die Ressourcen- und Truppenpakete
                    aus.
                </td>
            </tr>
        </table>
    </div>
</div>
<div class="box-container" style="margin-bottom: 20px;">
    <div class="box-header">Arena & Duelle</div>
    <div class="box-content box-content-bg">
        <table class="table faq-table" style="width: 100%; border: none;">
            <tr>
                <td class="td-gradient" style="width: 40%;" id="faq-arena-ablauf"><b>Wie funktioniert die Arena?</b>
                </td>
                <td>
                    In der Arena duellierst du dich mit anderen Herrschern im Ranglistensystem (ELO).
                    Jeder Spieler stellt eine standardisierte Streitmacht aus exakt
                    <b><?= fnum(ARENA_ARMY_UNIT_LIMIT) ?> Truppen</b>
                    und <b><?= fnum(ARENA_MAX_TECH_POINTS) ?> Technologie-Punkten</b> zusammen.
                    Verluste sind <b>fiktiv</b> – deine echten Soldaten im Dorf bleiben unberührt!
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-arena-saison"><b>Wann endet eine Saison?</b></td>
                <td>
                    Jede Saison läuft über einen <b>Kalendermonat</b>.
                    Sie endet genau <b>2 Tage vor Monatsende um 23:59 Uhr</b>, woraufhin alle Belohnungen ausgeschüttet
                    werden.
                    Während der 2-tägigen Saisonpause ruht der Kampfbetrieb, bevor am 1. Tag des neuen Monats die
                    nächste Saison startet.
                </td>
            </tr>
            <tr>
                <td class="td-gradient" id="faq-arena-belohnungen"><b>Welche Belohnungen gibt es?</b></td>
                <td>
                    Am Ende der Saison erhältst du basierend auf deiner Platzierung wertvolle Münzen sowie große
                    Rohstoff-Pakete
                    (Nahrung, Holz, Stein und Gold), die direkt in dein gewähltes Beute-Dorf transferiert werden.
                </td>
            </tr>
        </table>
    </div>
</div>