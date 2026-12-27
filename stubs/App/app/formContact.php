<?php

use App\Core\Mail\ContactEmail;

require_once __DIR__."/../config/config.php";
require_once __DIR__."/../class/_comprobaciones.php";
$comprobacion = new clase_comprobaciones;

if(isset($_POST)){ 

    $ip = $_SERVER['REMOTE_ADDR'];
    $datetime = date("H:i:s d-m-Y ");

    $nombre = $_POST["nombre"];
    $telefono = $_POST["telefono"];
    $correo = $_POST["correo"];    
    $consulta = $_POST["mensaje"];

    $respuesta = $_POST["respuesta"];
    $solucion = $_POST["solucion"];

    $lang = $_POST["lang"];

    //COMPROBACIÓN DE LANG
    $langs= require(__DIR__.'/../config/langs.php');
    if(!is_string($lang) || !in_array($lang, $langs, true)){
        $lang=$_ENV['LANG_DEFAULT'];
    }
    //--

    // OBTENEMOS LOS DATOS DEL JSON PARA MANEJAR CORREOS EN SU IDIOMA EN TODOS LOS ASPECTOS
    // Usamos ruta absoluta basada en __DIR__ para evitar problemas de path relativo
    $data = (array) json_decode(file_get_contents(__DIR__ . "/../config/languages/_email/{$lang}.json"));
    $data && extract($data);

    
    //LIQUID CAPTCHA
    //VACÍO
    if(empty($respuesta) || empty($solucion)){
        $fallo = true;
        $mensaje = $fallos->captcha1;
        $campo = "captcha_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    //MAL RESUELTA
    if($respuesta != $solucion){
        $fallo = true;
        $mensaje = $fallos->captcha2;
        $campo = "captcha_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }

    /* REVISIÓN CAMPO NOMBRE */
    /* comprobar que no venga vacío */
    if(empty($nombre)){
        $fallo = true;
        $mensaje = $fallos->nombre1;
        $campo = "nombre_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // NÚMERO
    if(is_numeric($nombre)){
        $fallo = true;
        $mensaje = $fallos->nombre2;
        $campo = "nombre_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // 4-40
    $numCaracteres = strlen($nombre);
    if($numCaracteres < 3 || $numCaracteres > 40){
        $fallo = true;
        $mensaje = $fallos->nombre3;
        $campo = "nombre_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // Los datos se escapan al renderizar HTML. El nombre también se usa en cabeceras.
    $nombre = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $nombre));


    // TELÉFONO
    // VACÍO
    if(empty($telefono)){
        $fallo = true;
        $mensaje = $fallos->tel1;
        $campo = "telefono_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // =9
    $telefono = str_replace(" ", "", $telefono);
    /* $telefono = str_replace("+34", "", $telefono); */
    
    $numCaracteres = strlen($telefono);
    if($numCaracteres >= 15){
        $fallo = true;
        $mensaje = $fallos->tel2;
        $campo = "telefono_error";
        devolver_respuesta($mensaje, $fallo, $campo); 
    }
    $telefono = trim($telefono);
    

    // CORREO
    // VACÍO (no obligatorio)
    if(empty($correo)){
        $fallo = true;
        $mensaje = $fallos->correo1;
        $campo = "correo_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }

    // NÚMERO
    if(is_numeric($correo)){
        $fallo = true;
        $mensaje = $fallos->correo2;
        $campo = "correo_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // >100
    $numCaracteres = strlen($correo);
    if($numCaracteres > 100){
        $fallo = true;
        $mensaje = $fallos->correo3;
        $campo = "correo_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // VALID
    if($comprobacion->validar_email($correo)==0 && !empty($correo)){
        $fallo = true;
        $mensaje = $fallos->correo4;
        $campo = "correo_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // CLEAN
    $correo = trim($correo);
    $correo = $comprobacion->minusculas($correo);


    // CONSULTA
    // VACÍO
    if(empty($consulta)){
        $fallo = true;
        $mensaje = $fallos->consulta1;
        $campo = "mensaje_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    // 10-500
    $numCaracteres = strlen($consulta);
    if($numCaracteres < 10 || $numCaracteres > 500){
        $fallo = true;
        $mensaje = $fallos->consulta2;
        $campo = "mensaje_error";
        devolver_respuesta($mensaje, $fallo, $campo);
    }
    $consulta = trim($consulta);

    $brand = trim((string) ($_ENV['MAIL_FROM_NAME'] ?? ''))
        ?: trim((string) $_ENV['EMISOR_NAME']);
    $domain = (string) $_ENV['DOMAIN'];
    $details = [
        'nombre' => $nombre,
        'telefono' => $telefono,
        'correo' => $correo,
        'datetime' => date('d/m/Y H:i'),
        'consulta' => $consulta,
    ];

    $destinatario = $_ENV['MAIL_ADMIN'];
    $nombreDestinatario = $_ENV['EMISOR_NAME'];
    $asunto = $_ENV['EMISOR_NAME']." | ". $consulta_admin->asunto ." ". $nombre;
    $mailAllowOperationalBcc = true;
    ['html' => $cuerpo, 'text' => $cuerpoTexto] = ContactEmail::create(
        __DIR__ . '/../templates/_formContactAdmin.html',
        $lang,
        $brand,
        $domain,
        $consulta_admin,
        $nombreDestinatario,
        $details
    );
    include __DIR__.'/_phpmailer.php';

    $destinatario = $correo;
    $nombreDestinatario = $nombre;
    $asunto = $_ENV['EMISOR_NAME']." | ". $consulta_user->asunto ." ". $nombre;
    ['html' => $cuerpo, 'text' => $cuerpoTexto] = ContactEmail::create(
        __DIR__ . '/../templates/_formContactUser.html',
        $lang,
        $brand,
        $domain,
        $consulta_user,
        $nombreDestinatario,
        $details
    );
    include __DIR__.'/_phpmailer.php';

    unset($mailAllowOperationalBcc);

       
    sleep(2);
    $fallo = false;
    $mensaje="El formulario se ha enviado con éxito";
    $campo = "";
    devolver_respuesta($mensaje, $fallo, $campo);


    /* gestión con bbdd */
    
}else{

    // NO ENTRA POR POST
    $fallo = true;
    $mensaje = "No se están recibiendo datos del formulario";
    $campo = "terminos_error";
    devolver_respuesta($mensaje, $fallo, $campo);
}


?>
