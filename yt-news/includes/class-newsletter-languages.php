<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Recipient copy follows the saved notice or draft, even when cron or a different administrator sends it. */
final class NewsletterLanguages
{
    private const NAMES = [
        'en'=>'English', 'nl'=>'Nederlands', 'de'=>'Deutsch', 'fr'=>'Français',
        'es'=>'Español', 'pt'=>'Português (Portugal)', 'pt_BR'=>'Português (Brasil)',
    ];
    private const CATALOG = ['de'=>'de_DE', 'fr'=>'fr_FR', 'es'=>'es_ES', 'pt'=>'pt_PT', 'pt_BR'=>'pt_BR', 'nl'=>'nl_NL'];

    public static function valid(mixed $code): bool
    {
        return is_string($code) && isset(self::NAMES[$code]);
    }

    public static function options(): array
    {
        return self::NAMES;
    }

    public static function fromLocale(string $locale): string
    {
        $parts = explode('_', strtolower(str_replace('-', '_', $locale)));
        if ($parts[0] === 'pt' && ($parts[1] ?? '') === 'br') { return 'pt_BR'; }
        return self::valid($parts[0]) ? $parts[0] : 'en';
    }

    public static function tag(string $code): string
    {
        return self::valid($code) ? str_replace('_', '-', $code) : 'en';
    }

    /** Respect installed regional language packs first. Only substitute a missing bundled file. */
    public static function catalog(string $file, string $domain): string
    {
        if ($domain !== 'yt-news' || !is_dir(dirname(__DIR__).'/languages')
            || realpath(dirname($file)) !== realpath(dirname(__DIR__).'/languages')
            || !preg_match('/\Ayt-news-([a-zA-Z_-]+)\.mo\z/', basename($file), $m) || is_file($file)) {
            return $file;
        }
        $locale = self::CATALOG[self::fromLocale($m[1])] ?? '';
        if ($locale === '' || is_file(substr($file, 0, -3).'.l10n.php')) { return $file; }
        return dirname($file).'/yt-news-'.$locale.'.mo';
    }

    public static function text(string $code, string $english): string
    {
        return self::COPY[$english][$code] ?? $english;
    }

    // Frozen delivery content must be independent of gettext filters and the WordPress user locale.
    private const COPY = [
        'I agree to receive %s by email. I can unsubscribe at any time using the link in each newsletter.' => [
            'nl'=>'Ik ga ermee akkoord dat ik %s per e-mail ontvang. Ik kan me op elk moment afmelden via de link in elke nieuwsbrief.',
            'de'=>'Ich bin damit einverstanden, %s per E-Mail zu erhalten. Über den Link in jedem Newsletter kann ich mich jederzeit abmelden.',
            'fr'=>'J’accepte de recevoir %s par e-mail. Je peux me désabonner à tout moment en utilisant le lien qui figure dans chaque newsletter.',
            'es'=>'Acepto recibir %s por correo electrónico. Puedo darme de baja en cualquier momento mediante el enlace incluido en cada boletín.',
            'pt'=>'Aceito receber %s por e-mail. Posso cancelar a subscrição a qualquer momento através da ligação incluída em cada newsletter.',
            'pt_BR'=>'Concordo em receber %s por e-mail. Posso cancelar minha inscrição a qualquer momento pelo link incluído em cada newsletter.',
        ],
        'this newsletter' => [
            'nl'=>'deze nieuwsbrief',
            'de'=>'diesen Newsletter',
            'fr'=>'cette newsletter',
            'es'=>'este boletín',
            'pt'=>'esta newsletter',
            'pt_BR'=>'esta newsletter',
        ],
        'I agree to receive the %s newsletter by email. I can unsubscribe at any time using the link included in each newsletter.' => [
            'nl'=>'Ik ga ermee akkoord dat ik de nieuwsbrief van %s per e-mail ontvang. Ik kan me op elk moment afmelden via de link in elke nieuwsbrief.',
            'de'=>'Ich bin damit einverstanden, den Newsletter von %s per E-Mail zu erhalten. Über den Link in jedem Newsletter kann ich mich jederzeit abmelden.',
            'fr'=>'J’accepte de recevoir la newsletter de %s par e-mail. Je peux me désabonner à tout moment en utilisant le lien qui figure dans chaque newsletter.',
            'es'=>'Acepto recibir el boletín de %s por correo electrónico. Puedo darme de baja en cualquier momento mediante el enlace incluido en cada boletín.',
            'pt'=>'Aceito receber a newsletter de %s por e-mail. Posso cancelar a subscrição a qualquer momento através da ligação incluída em cada newsletter.',
            'pt_BR'=>'Concordo em receber a newsletter de %s por e-mail. Posso cancelar minha inscrição a qualquer momento pelo link incluído em cada newsletter.',
        ],
        'I agree to receive the newsletter by email. I can unsubscribe at any time using the link included in each newsletter.' => [
            'nl'=>'Ik ga ermee akkoord dat ik de nieuwsbrief per e-mail ontvang. Ik kan me op elk moment afmelden via de link in elke nieuwsbrief.',
            'de'=>'Ich bin damit einverstanden, den Newsletter per E-Mail zu erhalten. Über den Link in jedem Newsletter kann ich mich jederzeit abmelden.',
            'fr'=>'J’accepte de recevoir la newsletter par e-mail. Je peux me désabonner à tout moment en utilisant le lien qui figure dans chaque newsletter.',
            'es'=>'Acepto recibir el boletín por correo electrónico. Puedo darme de baja en cualquier momento mediante el enlace incluido en cada boletín.',
            'pt'=>'Aceito receber a newsletter por e-mail. Posso cancelar a subscrição a qualquer momento através da ligação incluída em cada newsletter.',
            'pt_BR'=>'Concordo em receber a newsletter por e-mail. Posso cancelar minha inscrição a qualquer momento pelo link incluído em cada newsletter.',
        ],
        'Confirm your newsletter subscription' => [
            'nl'=>'Bevestig je aanmelding voor de nieuwsbrief',
            'de'=>'Bestätigen Sie Ihre Anmeldung zum Newsletter',
            'fr'=>'Confirmez votre inscription à la newsletter',
            'es'=>'Confirma tu suscripción al boletín',
            'pt'=>'Confirme a sua subscrição da newsletter',
            'pt_BR'=>'Confirme sua inscrição na newsletter',
        ],
        'Someone requested a subscription to this newsletter.' => [
            'nl'=>'Iemand heeft dit e-mailadres opgegeven voor de volgende nieuwsbrief.',
            'de'=>'Jemand hat diese E-Mail-Adresse zur Anmeldung für den folgenden Newsletter angegeben.',
            'fr'=>'Une demande d’inscription à la newsletter suivante a été effectuée avec cette adresse e-mail.',
            'es'=>'Alguien ha solicitado una suscripción a este boletín con esta dirección de correo electrónico.',
            'pt'=>'Alguém utilizou este endereço de e-mail para pedir uma subscrição da seguinte newsletter.',
            'pt_BR'=>'Alguém usou este endereço de e-mail para solicitar a inscrição na newsletter a seguir.',
        ],
        'Review subscription' => [
            'nl'=>'Aanmelding bekijken',
            'de'=>'Anmeldung prüfen',
            'fr'=>'Vérifier l’inscription',
            'es'=>'Revisar la suscripción',
            'pt'=>'Rever a subscrição',
            'pt_BR'=>'Revisar inscrição',
        ],
        'Read the details on the next page and choose whether to subscribe.' => [
            'nl'=>'Lees de informatie op de volgende pagina en kies daar of je je wilt aanmelden.',
            'de'=>'Lesen Sie die Informationen auf der nächsten Seite und entscheiden Sie dort, ob Sie den Newsletter abonnieren möchten.',
            'fr'=>'Consultez les informations sur la page suivante et décidez si vous souhaitez vous inscrire.',
            'es'=>'Lee los detalles en la página siguiente y decide si quieres suscribirte.',
            'pt'=>'Leia os detalhes na página seguinte e decida se pretende subscrever a newsletter.',
            'pt_BR'=>'Leia os detalhes na próxima página e decida se quer se inscrever.',
        ],
        'The confirmation link is valid for 48 hours.' => [
            'nl'=>'De bevestigingslink is 48 uur geldig.',
            'de'=>'Der Bestätigungslink ist 48 Stunden gültig.',
            'fr'=>'Le lien de confirmation est valable pendant 48 heures.',
            'es'=>'El enlace de confirmación es válido durante 48 horas.',
            'pt'=>'A ligação de confirmação é válida durante 48 horas.',
            'pt_BR'=>'O link de confirmação é válido por 48 horas.',
        ],
        'If you did not request this, ignore this email. You will not be subscribed.' => [
            'nl'=>'Heb je dit niet aangevraagd? Negeer dan deze e-mail. Je wordt niet aangemeld.',
            'de'=>'Wenn Sie diese Anmeldung nicht angefordert haben, ignorieren Sie diese E-Mail. Sie werden nicht angemeldet.',
            'fr'=>'Si vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail. Votre inscription ne sera pas enregistrée.',
            'es'=>'Si no has solicitado la suscripción, ignora este correo. La suscripción no se activará.',
            'pt'=>'Se não fez este pedido, ignore este e-mail. A subscrição não será ativada.',
            'pt_BR'=>'Se não fez essa solicitação, ignore este e-mail. Sua inscrição não será ativada.',
        ],
        'Unsubscribe from this list or all newsletters' => [
            'nl'=>'Afmelden voor deze of alle nieuwsbrieven',
            'de'=>'Diesen oder alle Newsletter abbestellen',
            'fr'=>'Se désabonner de cette liste ou de toutes les newsletters',
            'es'=>'Darse de baja de esta lista o de todos los boletines',
            'pt'=>'Cancelar a subscrição desta lista ou de todas as newsletters',
            'pt_BR'=>'Cancelar a inscrição nesta lista ou em todas as newsletters',
        ],
        '[Test] Review your subscription' => [
            'nl'=>'[Test] Controleer je aanmelding',
            'de'=>'[Test] Prüfen Sie Ihre Anmeldung',
            'fr'=>'[Test] Vérifiez votre inscription',
            'es'=>'[Prueba] Revisa tu suscripción',
            'pt'=>'[Teste] Reveja a sua subscrição',
            'pt_BR'=>'[Teste] Revise sua inscrição',
        ],
        'This is a test. No email was sent.' => [
            'nl'=>'Dit is een test. Er is geen e-mail verstuurd.',
            'de'=>'Dies ist ein Test. Es wurde keine E-Mail versendet.',
            'fr'=>'Ceci est un test. Aucun e-mail n’a été envoyé.',
            'es'=>'Esto es una prueba. No se ha enviado ningún correo electrónico.',
            'pt'=>'Este é um teste. Não foi enviado nenhum e-mail.',
            'pt_BR'=>'Este é um teste. Nenhum e-mail foi enviado.',
        ],
        'Newsletter' => [
            'nl'=>'Nieuwsbrief',
            'de'=>'Newsletter',
            'fr'=>'Newsletter',
            'es'=>'Boletín',
            'pt'=>'Newsletter',
            'pt_BR'=>'Newsletter',
        ],
        'Organization' => [
            'nl'=>'Organisatie',
            'de'=>'Organisation',
            'fr'=>'Organisation',
            'es'=>'Organización',
            'pt'=>'Organização',
            'pt_BR'=>'Organização',
        ],
        'You decide whether to confirm the test subscription on the next page.' => [
            'nl'=>'Je bevestigt de testaanmelding pas als je daar op de volgende pagina voor kiest.',
            'de'=>'Auf der nächsten Seite entscheiden Sie, ob Sie die Testanmeldung bestätigen möchten.',
            'fr'=>'Sur la page suivante, vous pourrez choisir de confirmer ou non l’inscription de test.',
            'es'=>'En la página siguiente podrás decidir si quieres confirmar la suscripción de prueba.',
            'pt'=>'Na página seguinte, pode decidir se quer confirmar a subscrição de teste.',
            'pt_BR'=>'Na próxima página, você poderá decidir se quer confirmar a inscrição de teste.',
        ],
        'This private link expires on %s UTC.' => [
            'nl'=>'Deze persoonlijke link verloopt op %s UTC.',
            'de'=>'Dieser persönliche Link läuft am %s UTC ab.',
            'fr'=>'Ce lien privé expire le %s UTC.',
            'es'=>'Este enlace privado caduca el %s UTC.',
            'pt'=>'Esta ligação privada expira em %s UTC.',
            'pt_BR'=>'Este link privado expira em %s UTC.',
        ],
        'If you did not request this test, you can ignore this message.' => [
            'nl'=>'Heb je deze test niet aangevraagd? Dan kun je dit bericht negeren.',
            'de'=>'Wenn Sie diesen Test nicht angefordert haben, können Sie diese Nachricht ignorieren.',
            'fr'=>'Si vous n’avez pas demandé ce test, vous pouvez ignorer ce message.',
            'es'=>'Si no has solicitado esta prueba, puedes ignorar este mensaje.',
            'pt'=>'Se não pediu este teste, pode ignorar esta mensagem.',
            'pt_BR'=>'Se você não solicitou este teste, pode ignorar esta mensagem.',
        ],
        'Contact' => [
            'nl'=>'Contact',
            'de'=>'Kontakt',
            'fr'=>'Contact',
            'es'=>'Contacto',
            'pt'=>'Contacto',
            'pt_BR'=>'Contato',
        ],
        'Unsubscribe from this list' => [
            'nl'=>'Afmelden voor deze lijst',
            'de'=>'Von dieser Liste abmelden',
            'fr'=>'Se désabonner de cette liste',
            'es'=>'Darse de baja de esta lista',
            'pt'=>'Cancelar a subscrição desta lista',
            'pt_BR'=>'Cancelar a inscrição nesta lista',
        ],
        'Unsubscribe from all lists' => [
            'nl'=>'Afmelden voor alle lijsten',
            'de'=>'Von allen Listen abmelden',
            'fr'=>'Se désabonner de toutes les listes',
            'es'=>'Darse de baja de todas las listas',
            'pt'=>'Cancelar a subscrição de todas as listas',
            'pt_BR'=>'Cancelar a inscrição em todas as listas',
        ],
        'Preview only. Unsubscribe links are inactive. Do not send this template.' => [
            'nl'=>'Alleen een voorbeeld. De afmeldlinks zijn inactief. Verstuur dit sjabloon niet.',
            'de'=>'Nur zur Vorschau. Die Abmeldelinks sind inaktiv. Versenden Sie diese Vorlage nicht.',
            'fr'=>'Aperçu uniquement. Les liens de désabonnement sont inactifs. N’envoyez pas ce modèle.',
            'es'=>'Solo para la vista previa. Los enlaces para darse de baja están inactivos. No envíes esta plantilla.',
            'pt'=>'Apenas para pré-visualização. As ligações para cancelar a subscrição estão inativas. Não envie este modelo.',
            'pt_BR'=>'Apenas para visualização. Os links de cancelamento de inscrição estão inativos. Não envie este modelo.',
        ],
        'One-time test email. You have not been subscribed. The unsubscribe links are inactive.' => [
            'nl'=>'Eenmalige testmail. Je bent nergens voor aangemeld. De afmeldlinks zijn inactief.',
            'de'=>'Einmalige Test-E-Mail. Sie wurden für keinen Newsletter angemeldet. Die Abmeldelinks sind inaktiv.',
            'fr'=>'E-mail de test unique. Vous n’avez souscrit aucun abonnement. Les liens de désabonnement sont inactifs.',
            'es'=>'Correo de prueba único. No te has suscrito a ninguna lista. Los enlaces para darte de baja están inactivos.',
            'pt'=>'Mensagem de teste enviada uma única vez. Não foi feita qualquer subscrição. As ligações para cancelar a subscrição estão inativas.',
            'pt_BR'=>'E-mail de teste enviado uma única vez. Você não foi inscrito em nenhuma lista. Os links de cancelamento de inscrição estão inativos.',
        ],
        'Unsubscribe from these lists' => [
            'nl'=>'Afmelden voor deze lijsten',
            'de'=>'Von diesen Listen abmelden',
            'fr'=>'Se désabonner de ces listes',
            'es'=>'Darse de baja de estas listas',
            'pt'=>'Cancelar a subscrição destas listas',
            'pt_BR'=>'Cancelar a inscrição nestas listas',
        ],
        'The first option covers only the lists used for this newsletter.' => [
            'nl'=>'De eerste optie geldt alleen voor de lijsten van deze nieuwsbrief.',
            'de'=>'Die erste Option gilt nur für die Listen, über die Sie diesen Newsletter erhalten haben.',
            'fr'=>'La première option concerne uniquement les listes utilisées pour cette newsletter.',
            'es'=>'La primera opción solo afecta a las listas utilizadas para este boletín.',
            'pt'=>'A primeira opção aplica-se apenas às listas usadas para enviar esta newsletter.',
            'pt_BR'=>'A primeira opção vale apenas para as listas usadas para enviar esta newsletter.',
        ],
        'The first option covers only the list used for this newsletter.' => [
            'nl'=>'De eerste optie geldt alleen voor de lijst van deze nieuwsbrief.',
            'de'=>'Die erste Option gilt nur für die Liste, über die Sie diesen Newsletter erhalten haben.',
            'fr'=>'La première option concerne uniquement la liste utilisée pour cette newsletter.',
            'es'=>'La primera opción solo afecta a la lista utilizada para este boletín.',
            'pt'=>'A primeira opção aplica-se apenas à lista usada para enviar esta newsletter.',
            'pt_BR'=>'A primeira opção vale apenas para a lista usada para enviar esta newsletter.',
        ],
        'Read more' => [
            'nl'=>'Lees verder',
            'de'=>'Weiterlesen',
            'fr'=>'Lire la suite',
            'es'=>'Leer más',
            'pt'=>'Ler mais',
            'pt_BR'=>'Leia mais',
        ],
    ];
}
