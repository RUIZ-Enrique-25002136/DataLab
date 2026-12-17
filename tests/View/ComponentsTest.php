<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\View\Alert;
use App\View\Button;
use App\View\Card;
use App\View\Component;
use App\View\Form;
use App\View\Head;
use App\View\Input;
use App\View\ItemList;
use App\View\Layout;
use App\View\Link;
use App\View\Meta;
use App\View\Paragraph;
use App\View\Select;
use App\View\Strong;
use App\View\Tag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class ComponentsTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testComponentBaseToStringEscapingAndRenderAll(): void
    {
        $this->assertTrue((new ReflectionClass(Component::class))->isAbstract());

        $custom = new class extends Component {
            public function render(): string
            {
                return '<div>' . $this->renderAll([]) . $this->renderAll([
                    'plain & "quoted" \'single\' <tag>',
                    new Strong('<b>bold</b>'),
                    '',
                ]) . '</div>';
            }
        };

        $expected = '<div>plain &amp; &quot;quoted&quot; &#039;single&#039; &lt;tag&gt;<strong>&lt;b&gt;bold&lt;/b&gt;</strong></div>';
        $this->assertSame($expected, $custom->render());
        $this->assertSame($expected, (string) $custom);
    }

    public function testAlertReturnsEmptyStringWhenEmptyAndRendersEscapedList(): void
    {
        $this->assertSame('', (new Alert([]))->render());
        $this->assertSame('', (string) new Alert([], 'success'));

        $default = new Alert(['Erreur 1', '<script>x</script>']);
        $this->assertSame(
            '<ul class="alert alert-danger"><li>Erreur 1</li><li>&lt;script&gt;x&lt;/script&gt;</li></ul>',
            $default->render()
        );

        $custom = new Alert(["C'est ok"], 'success "x"');
        $this->assertSame(
            '<ul class="alert alert-success &quot;x&quot;"><li>C&#039;est ok</li></ul>',
            $custom->render()
        );
    }

    public function testButtonDefaultsCustomValuesAndEscaping(): void
    {
        $btn = new Button('Valider', 'action', 'save');
        $this->assertSame(
            '<button type="submit" name="action" value="save" class="btn btn-primary">Valider</button>',
            $btn->render()
        );

        $escaped = new Button('<b>"Go"</b>', 'n"', "v'", 'button', 'c"x');
        $this->assertSame(
            '<button type="button" name="n&quot;" value="v&#039;" class="c&quot;x">&lt;b&gt;&quot;Go&quot;&lt;/b&gt;</button>',
            $escaped->render()
        );
    }

    public function testCardDefaultsNestingAndEscaping(): void
    {
        $this->assertSame('<div class="card"></div>', (new Card())->render());

        $card = new Card(['Hello ', new Strong('World')], 'card "custom"');
        $this->assertSame(
            '<div class="card &quot;custom&quot;">Hello <strong>World</strong></div>',
            $card->render()
        );
    }

    public function testFormInjectsCsrfTokenRendersChildrenAndEscapesAttributes(): void
    {
        $token = Csrf::token();
        $form = new Form('post', '/submit?a=1&b=2', [
            new Input('email', 'Email', 'email'),
            'text <raw>',
        ], 'my-form');

        $html = $form->render();
        $this->assertStringContainsString('<form method="post" action="/submit?a=1&amp;b=2" class="my-form">', $html);
        $this->assertStringContainsString('<input type="hidden" name="csrf" value="' . $token . '">', $html);
        $this->assertStringContainsString('text &lt;raw&gt;', $html);
        $this->assertStringEndsWith('</form>', $html);
    }

    public function testFormInjectsCsrfEvenForGetMethodAndEmptyForm(): void
    {
        // Documente le comportement actuel : Form émet un champ csrf même en GET
        $html = (new Form('get', '/search'))->render();
        $this->assertStringContainsString('<form method="get" action="/search" class="">', $html);
        $this->assertStringContainsString('<input type="hidden" name="csrf" value="' . Csrf::token() . '">', $html);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function headLevelProvider(): array
    {
        return [
            'h1'     => [1, '<h1>Titre</h1>'],
            'h2'     => [2, '<h2>Titre</h2>'],
            'h6'     => [6, '<h6>Titre</h6>'],
            'h0'     => [0, '<h0>Titre</h0>'],
            'h7'     => [7, '<h7>Titre</h7>'],
            'h-1'    => [-1, '<h-1>Titre</h-1>'],
        ];
    }

    #[DataProvider('headLevelProvider')]
    public function testHeadRendersLevelWithoutClamping(int $level, string $expected): void
    {
        $this->assertSame($expected, (new Head('Titre', $level))->render());
    }

    public function testHeadDefaultLevelAndEscaping(): void
    {
        $this->assertSame('<h1>&lt;script&gt;&amp;&#039;</h1>', (new Head("<script>&'"))->render());
    }

    public function testInputDefaultsExtraAttributesAndEscaping(): void
    {
        $basic = new Input('username', "Nom d'utilisateur");
        $expected = "<p>\n    <label for=\"username\">Nom d&#039;utilisateur</label><br>\n    <input type=\"text\" id=\"username\" name=\"username\" value=\"\" required>\n</p>\n";
        $this->assertSame($expected, $basic->render());

        $full = new Input('login', 'Pseudo', 'text', 'alice', [
            'minlength'   => 3,
            'maxlength'   => 30,
            'autofocus'   => null,
            'disabled'    => false,
            'readonly'    => true,
            'required'    => false,
            'placeholder' => 'Ex: "bob"',
        ]);
        $html = $full->render();
        $this->assertStringContainsString('minlength="3"', $html);
        $this->assertStringContainsString('maxlength="30"', $html);
        $this->assertStringContainsString(' autofocus', $html);
        $this->assertStringNotContainsString('autofocus=', $html);
        $this->assertStringNotContainsString('disabled', $html);
        // Documente le comportement actuel : true est rendu en ="1" et required reste toujours présent
        $this->assertStringContainsString('readonly="1"', $html);
        $this->assertStringContainsString('required minlength="3"', $html);
        $this->assertStringContainsString('placeholder="Ex: &quot;bob&quot;"', $html);
    }

    public function testInputIndexedAttributeRendersNumericKey(): void
    {
        // Documente le comportement actuel (observé dans reset_password.php)
        $html = (new Input('pwd', 'Pwd', 'password', '', ['required']))->render();
        $this->assertStringContainsString('required 0="required"', $html);
    }

    public function testInputDoesNotRejectWhitespaceInAttributeName(): void
    {
        // Documente l'absence de validation des noms d'attributs dans Input::renderAttributs()
        $html = (new Input('x', 'X', 'text', '', ['data-a onmouseover=alert(1)' => '1']))->render();
        $this->assertStringContainsString('data-a onmouseover=alert(1)="1"', $html);
    }

    public function testItemListEmptyMixedItemsAndEscaping(): void
    {
        $this->assertSame('<ul></ul>', (new ItemList())->render());

        $list = new ItemList(['un', '<b>deux</b>', new Link('trois', '/3', 'lnk')]);
        $this->assertSame(
            '<ul><li>un</li><li>&lt;b&gt;deux&lt;/b&gt;</li><li><a href="/3" class="lnk">trois</a></li></ul>',
            $list->render()
        );
    }

    public function testLinkEscapesAllFieldsAndAllowsJavascriptScheme(): void
    {
        $this->assertSame(
            '<a href="/home?x=1&amp;y=2" class="btn">L&#039;accueil</a>',
            (new Link("L'accueil", '/home?x=1&y=2', 'btn'))->render()
        );

        // Documente l'absence de filtrage de schéma URL (ex. javascript:) dans Link
        $this->assertSame(
            '<a href="javascript:alert(1)" class="">click</a>',
            (new Link('click', 'javascript:alert(1)', ''))->render()
        );
    }

    public function testMetaRendersUnquotedAttributesAndDocumentsInjectionRisk(): void
    {
        // Documente le bug PR #80 : Meta::render() n'entoure pas ses attributs de guillemets
        $refresh = new Meta('refresh', '', '', '1;url=/');
        $this->assertSame('<meta charset= http-equiv=refresh name= content=1;url=/>', $refresh->render());

        $injected = new Meta('', 'utf-8', 'desc', 'x onload=alert(1)');
        $this->assertSame('<meta charset=utf-8 http-equiv= name=desc content=x onload=alert(1)>', $injected->render());
    }

    public function testParagraphWithAndWithoutClassAndMixedChildren(): void
    {
        $this->assertSame('<p></p>', (new Paragraph())->render());
        $this->assertSame('<p>Salut &amp; <strong>toi</strong></p>', (new Paragraph(['Salut & ', new Strong('toi')]))->render());
        $this->assertSame('<p class="lead &quot;x&quot;">Texte</p>', (new Paragraph(['Texte'], 'lead "x"'))->render());
    }

    public function testSelectRendersOptionsSelectedStateAndEscapesLabels(): void
    {
        $select = new Select('role', [1 => 'Élève', 2 => '<b>Prof</b>', 3 => 'Admin'], 2, 'Rôle "Alice"');
        $this->assertSame(
            '<select name="role" aria-label="Rôle &quot;Alice&quot;"><option value="1">Élève</option><option value="2" selected>&lt;b&gt;Prof&lt;/b&gt;</option><option value="3">Admin</option></select>',
            $select->render()
        );

        // Aucune option sélectionnée si $selected ne correspond à aucune clé
        $none = new Select('r', [1 => 'A'], 99);
        $this->assertStringNotContainsString(' selected', $none->render());
        $this->assertStringContainsString('aria-label=""', $none->render());
    }

    public function testSelectEmptyOptionsAndUnescapedStringKey(): void
    {
        $this->assertSame('<select name="empty" aria-label=""></select>', (new Select('empty', [], 0))->render());

        // Documente l'absence de $this->e() sur la clé $value de Select::render()
        /** @phpstan-ignore argument.type */
        $select = new Select('r', ['1" onclick="alert(1)' => 'Bad'], 0);
        $this->assertStringContainsString('<option value="1" onclick="alert(1)">Bad</option>', $select->render());
    }

    public function testStrongEscapesContent(): void
    {
        $this->assertSame('<strong></strong>', (new Strong(''))->render());
        $this->assertSame('<strong>a &lt; b &amp; &quot;c&quot;</strong>', (new Strong('a < b & "c"'))->render());
    }

    public function testTagRendersClassAttributesPrecedenceAndChildren(): void
    {
        $this->assertSame('<span></span>', (new Tag('span'))->render());

        $tag = new Tag('td', ['Val <1>'], 'cell', ['data-id' => 42, 'colspan' => '2']);
        $this->assertSame('<td class="cell" data-id="42" colspan="2">Val &lt;1&gt;</td>', $tag->render());

        // $class est prioritaire sur $attributes['class'] via l'union de tableaux
        $precedence = new Tag('div', [], 'primary', ['class' => 'ignored', 'id' => 'box']);
        $this->assertSame('<div class="primary" id="box"></div>', $precedence->render());

        // Lorsque $class est vide, $attributes['class'] est conservé
        $attrClass = new Tag('div', [], '', ['class' => 'from-attr']);
        $this->assertSame('<div class="from-attr"></div>', $attrClass->render());

        // Documente l'absence de validation des espaces dans le nom de balise et d'attribut
        $unsafe = new Tag('div onclick=alert(1)', [], '', ['x onfocus=y' => 'z']);
        $this->assertSame('<div onclick=alert(1) x onfocus=y="z"></div onclick=alert(1)>', $unsafe->render());
    }

    public function testLayoutGuestAndAuthenticatedNavigationAndEscaping(): void
    {
        $guest = (new Layout('Titre <x>', null, [new Paragraph(['Corps']), ' & brut'], '/login'))->render();
        $this->assertStringContainsString('<title>Titre &lt;x&gt; - SAE S3</title>', $guest);
        $this->assertStringContainsString('<a href="/" class="brand">SAE S3</a>', $guest);
        // Depuis PR #126, le lien /register a été retiré de la navigation invité
        $this->assertStringNotContainsString('/register', $guest);
        $this->assertStringContainsString('<a href="/login" class="nav-item active">Connexion</a>', $guest);
        $this->assertStringContainsString('<p>Corps</p> &amp; brut', $guest);
        $this->assertStringNotContainsString('user-badge', $guest);
        $this->assertStringContainsString('<a href="/legal-notice">Notice légale</a>', $guest);
        $this->assertStringContainsString('<a href="/sitemap">Plan du site</a>', $guest);

        $auth = (new Layout('Espace', ['id' => 1, 'email' => '<b>a@b.fr</b>'], [], '/unknown'))->render();
        $this->assertStringContainsString('<span class="user-badge">&lt;b&gt;a@b.fr&lt;/b&gt;</span>', $auth);
        $this->assertStringContainsString('<a href="/members" class="nav-item">Membres</a>', $auth);
        $this->assertStringContainsString('<a href="/account" class="nav-item">Mon compte</a>', $auth);
        $this->assertStringContainsString('<a href="/logout" class="nav-item nav-logout">Déconnexion</a>', $auth);
        // Aucun lien actif si currentPath ne correspond à aucun chemin de nav
        $this->assertStringNotContainsString(' active"', $auth);

        // Utilisateur sans clé id (conforme au PHPDoc array{id?: int, email: string}) et slash final non actif
        $noId = (new Layout('Test', ['email' => 'noid@b.fr'], [], '/login/'))->render();
        $this->assertStringContainsString('<span class="user-badge">noid@b.fr</span>', $noId);
        $this->assertStringNotContainsString(' active"', $noId);

        // /logout n'est pas rendu via Layout::link() et ne reçoit donc jamais la classe active
        $logoutPath = (new Layout('Bye', ['email' => 'a@b.fr'], [], '/logout'))->render();
        $this->assertStringContainsString('<a href="/logout" class="nav-item nav-logout">Déconnexion</a>', $logoutPath);
        $this->assertStringNotContainsString(' active"', $logoutPath);

        // Navigation dépendante du rôle : élève, prof, rôle omis ou inconnu ne voient pas les liens admin
        foreach ([null, 0, 1, 2, 4, 99] as $role) {
            $u = $role === null ? ['email' => 'u@b.fr'] : ['email' => 'u@b.fr', 'role' => $role];
            $html = (new Layout('T', $u, [], '/'))->render();
            $this->assertStringNotContainsString('/admin/groups', $html);
            $this->assertStringNotContainsString('/adminRole', $html);
        }

        // Administrateur : voit Groupes et Rôles avec classe active sur le chemin courant, mais pas /admin/users/new
        $adminGroups = (new Layout('G', ['id' => 1, 'email' => 'a@univ-amu.fr', 'role' => 3], [], '/admin/groups'))->render();
        $this->assertStringContainsString('<a href="/admin/groups" class="nav-item active">Groupes</a>', $adminGroups);
        $this->assertStringContainsString('<a href="/adminRole" class="nav-item">Rôles</a>', $adminGroups);
        $this->assertStringNotContainsString('/admin/users/new', $adminGroups);

        $adminRoles = (new Layout('R', ['id' => 1, 'email' => 'a@univ-amu.fr', 'role' => 3], [], '/adminRole'))->render();
        $this->assertStringContainsString('<a href="/admin/groups" class="nav-item">Groupes</a>', $adminRoles);
        $this->assertStringContainsString('<a href="/adminRole" class="nav-item active">Rôles</a>', $adminRoles);

        // Cast (int) sur role : chaîne '3' traitée comme admin
        /** @phpstan-ignore argument.type */
        $adminStringRole = (new Layout('S', ['email' => 'a@univ-amu.fr', 'role' => '3'], [], '/'))->render();
        $this->assertStringContainsString('href="/admin/groups"', $adminStringRole);
    }

    public function testAuditEdgeCasesAcrossComponents(): void
    {
        // Alert avec chaîne vide rend tout de même un <li> vide ; type vide rend "alert alert-"
        $this->assertSame('<ul class="alert alert-"><li></li></ul>', (new Alert([''], ''))->render());

        // Card garde class="" quand vide, contrairement à Paragraph qui l'omet
        $this->assertSame('<div class=""></div>', (new Card([], ''))->render());
        $this->assertSame('<p></p>', (new Paragraph([], ''))->render());
        $this->assertSame('<p class="0">0</p>', (new Paragraph(['0'], '0'))->render());

        // Button vide et types alternatifs
        $this->assertSame(
            '<button type="reset" name="" value="" class=""></button>',
            (new Button('', '', '', 'reset', ''))->render()
        );

        // Input : attributs 0, chaîne vide, échappement du nom/type/label/value, required toujours forcé
        $input = (new Input('f"1', 'L<1>', 't"1', 'v<1>', [
            'min'      => 0,
            'title'    => '',
            'required' => 'required',
        ]))->render();
        $this->assertStringContainsString('type="t&quot;1"', $input);
        $this->assertStringContainsString('id="f&quot;1" name="f&quot;1" value="v&lt;1&gt;" required', $input);
        $this->assertStringContainsString('min="0"', $input);
        $this->assertStringContainsString('title=""', $input);
        $this->assertSame(1, substr_count($input, 'required'));

        // Input type hidden encapsulé dans <p><label><br> avec required
        $hidden = (new Input('tok', '', 'hidden', 'abc'))->render();
        $this->assertStringContainsString('<label for="tok"></label><br>', $hidden);
        $this->assertStringContainsString('<input type="hidden" id="tok" name="tok" value="abc" required>', $hidden);

        // Tag : class '0' émise, booléens/null castés en string, balise vide non auto-fermante
        $this->assertSame('<span class="0" a="" b="" c="1" d="0"></span>', (new Tag('span', [], '0', [
            'a' => false,
            'b' => null,
            'c' => true,
            'd' => 0,
        ]))->render());
        $this->assertSame('<br></br>', (new Tag('br'))->render());

        // Select : clé entière 0 sélectionnée, échappement du name
        $this->assertSame(
            '<select name="s&quot;1" aria-label="L"><option value="0" selected>Zéro</option></select>',
            (new Select('s"1', [0 => 'Zéro'], 0, 'L'))->render()
        );

        // Meta échappe bien <, >, ", ' même sans guillemets
        $this->assertSame(
            '<meta charset=utf-8 http-equiv=&quot; name=&lt; content=&#039;&gt;>',
            (new Meta('"', 'utf-8', '<', "'>"))->render()
        );

        // ItemList imbriquée
        $nested = (new ItemList(['a', new ItemList(['b'])]))->render();
        $this->assertSame('<ul><li>a</li><li><ul><li>b</li></ul></li></ul>', $nested);

        // Strong avec '0'
        $this->assertSame('<strong>0</strong>', (new Strong('0'))->render());

        // Form : échappement de method et stabilité du jeton CSRF sur deux rendus
        $f1 = (new Form('post"x', '/a', [], 'c"1'))->render();
        $f2 = (new Form('post', '/b'))->render();
        $this->assertStringContainsString('method="post&quot;x"', $f1);
        $this->assertStringContainsString('class="c&quot;1"', $f1);
        $this->assertStringContainsString('value="' . Csrf::token() . '"', $f2);
    }
}
