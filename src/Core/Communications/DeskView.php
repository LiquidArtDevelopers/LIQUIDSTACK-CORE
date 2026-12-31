<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Http\{WebAdminPageAssets,WebAdminUi as Ui};

final class DeskView
{
    public static function assets(): WebAdminPageAssets
    {
        $base = '/assets/modules/webadmin/communications/';
        return new WebAdminPageAssets([
            '/assets/modules/webadmin/webadmin-communications.css',
            $base.'composer.css',$base.'desk.css',$base.'audience.css',
        ],array_map(static fn(string $name): string => $base.$name.'.js',[
            'editor','dialog-water','dialog-motion','compose','audience','library','desk'
        ]));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }

    public static function render(string $path,string $csrf,array $audienceData,array $drafts,array $posts,
        array $history,?array $sender,?array $signature,?array $worker,string $default): string
    {
        ob_start();
        try {
            require __DIR__.'/desk/template.php';
            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public static function editorDialog(): string
    {
        $file = Ui::text('Imagen JPG o PNG · Hasta 5 MiB','JPG edo PNG irudia · 5 MiB gehienez');
        $cancel = Ui::text('Cancelar','Utzi');
        $apply = Ui::text('Insertar','Txertatu');
        return <<<HTML
            <dialog class="compose-dialog" aria-labelledby="compose-dialog-title">
                <form method="dialog">
                    <h2 id="compose-dialog-title"></h2>
                    <label data-file-picker>$file
                        <input type="file" accept=".png,.jpg,.jpeg" name="image">
                    </label>
                    <label><span data-dialog-label></span><input type="text" name="detail" maxlength="250"></label>
                    <div class="compose-inline">
                        <button type="button" class="compose-btn" data-cancel>$cancel</button>
                        <button type="submit" class="compose-btn primary" value="apply">$apply</button>
                    </div>
                </form>
            </dialog>
HTML;
    }
}
