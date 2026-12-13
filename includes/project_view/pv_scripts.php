<?php
// File: includes/project_view/pv_scripts.php
// <script src> tags for the project details page scripts in
// assets/js/project_view/. ?v= is the file's modified time, so the browser
// keeps a script between visits and fetches it again only after it changes.
if (!function_exists('pvScriptTags')) {
    function pvScriptTags(array $numbers): string
    {
        $out = '';
        foreach ($numbers as $n) {
            $file = sprintf('pv_js_%02d.js', $n);
            $path = dirname(__DIR__, 2) . '/assets/js/project_view/' . $file;
            $out .= '<script src="' . getUrl('assets/js/project_view/' . $file) . '?v=' . @filemtime($path) . '"></script>' . "\n";
        }
        return $out;
    }
}
