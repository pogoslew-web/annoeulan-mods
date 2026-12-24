<?php
/*
 * Annoeu'LAN — routeur pour le serveur intégré de PHP (lancer-serveur-lan.bat / .sh).
 * Sert le site tel quel, mais refuse l'accès direct à data/, lib/ et serveurs/ (le serveur intégré ignore les .htaccess).
 */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if (preg_match('#(^|/)(data|lib|serveurs)(/|$)#i', $path) || preg_match('#/\.#', $path) || preg_match('#^/serveur-lan\.php#i', $path)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Accès refusé.';
    return true;
}
// Pages et données en direct : jamais en cache. Images, styles et scripts : cache court.
if (preg_match('#\.(jpe?g|png|gif|webp|svg|ico|woff2?)$#i', $path)) header('Cache-Control: public, max-age=86400');
elseif (preg_match('#\.(css|js)$#i', $path)) header('Cache-Control: no-cache');
return false;   // laisse le serveur intégré servir le fichier (ou exécuter le .php)
