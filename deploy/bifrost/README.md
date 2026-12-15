# Bifrost · LiveKit y TURN en Laravel Forge

**Bifrost ya instalado:** no ejecutes `install.sh` ni reemplaces el sincronizador en producción.
El servidor existente tiene una copia autónoma en `/usr/local/sbin/bifrost-forge-tls` y su propio
temporizador. Publicar CMS8 no actualiza esa copia. Para revisarlo, usá la sección de mantenimiento.

Esta carpeta reemplaza la instalación con Certbot y las dos migraciones intermedias de HTTP y TLS.
Para servidores **nuevos** se parte de dos certificados emitidos por Forge. No se necesita Certbot
ni un token de la API de Forge. El instalador no modifica los sitios ni sus certificados originales.

- `config.example`: parámetros del servidor, sin credenciales.
- `install.sh`: comprueba el host e instala LiveKit, el proxy, Supervisor y el temporizador.
- `sync-tls.sh`: genera la misma configuración TLS en la instalación y en cada renovación.

## 1. Preparar un servidor nuevo

Usá un servidor Web de Forge dedicado a videollamadas, con Ubuntu, IPv4 pública asignada a una interfaz,
Nginx 1.25.5 o superior con `stream`, `stream_ssl` y `http_realip`, Supervisor, systemd, UFW, OpenSSL,
curl y herramientas estándar de Ubuntu. Arquitecturas: ARM64 o AMD64, con el paquete correspondiente.
No uses un worker ni un servidor con aplicaciones web. No se instala CMS8 ni el juego aquí.

1. Creá dos registros **A** sin proxy para los nombres RTC y TURN, apuntando solo a la IPv4 del servidor.
   No publiques AAAA sin conectividad IPv6 comprobada.
2. Creá ambos sitios en Forge, uno por nombre. Deben quedar únicamente `000-catch-all` y los dos
   dominios en `/etc/nginx/sites-enabled/`. No agregues alias ni otros sitios.
3. En Forge, emití y activá **un certificado distinto por dominio** con Let's Encrypt y DNS-01.
   Conservá los CNAME de validación que indica Forge para renovar. No uses HTTP-01: en instalaciones
   nuevas el puerto 80 responde 404. [Documentación de Forge](https://laravel.com/forge/docs/sites/domains).
4. En el firewall de Forge y, si corresponde, en el del proveedor, mantené SSH para administración y permití:
   - TCP `443`: señalización segura y TURN/TLS, diferenciados por nombre de dominio.
   - TCP `7881`: transporte ICE alternativo.
   - UDP `7882:7885`: medios en tiempo real.
   - UDP `3478`: TURN.

   No abras `7880`, `8088` ni `5349` al exterior. El instalador comprueba UFW activo, entrada denegada
   por defecto y las reglas públicas indicadas. No cambia el firewall. Revisá `sudo ufw status verbose`
   si Forge agrupa reglas bajo otro nombre.

## 2. Configurar e instalar

Copiá los archivos de esta carpeta a un directorio privado de root (por ejemplo `/root/bifrost`).
Usá una sesión administrativa allí. No ejecutes scripts como root desde una carpeta editable por la aplicación.

```bash
cd /root/bifrost
cp config.example .env
nano .env
```

El ejemplo corresponde al Bifrost original. Cambiá los valores para el nuevo servidor:

- `HOST_NAME`: resultado de `hostname -s`. `PUBLIC_IP`: IPv4 pública del host.
- `RTC_HOST` y `TURN_HOST`: nombres completos, en minúsculas y sin protocolo.
- `RTC_DOMAIN_ID` y `TURN_DOMAIN_ID`: **ID del dominio**, no del sitio ni del certificado.
  En cada archivo de `/etc/nginx/sites-enabled/<dominio>`, la directiva `ssl_certificate` debe apuntar a
  `/etc/nginx/ssl/domains/<ID_DOMINIO>/<ID_CERTIFICADO>/server.crt` y la clave vecina a `server.key`.
- `LIVEKIT_VERSION`, `LIVEKIT_ARCH` y `LIVEKIT_SHA256`: versión, arquitectura y SHA-256 del archivo oficial.
  Descargá el paquete de [LiveKit Releases](https://github.com/livekit/livekit/releases) y verificá su
  hash contra el publicado para esa versión. Dejalo junto a `install.sh` con su nombre original,
  por ejemplo `livekit_1.14.0_linux_arm64.tar.gz`. No reutilices el hash al cambiar de arquitectura o versión.

Una entrada `CLAVE=valor` por línea, sin comillas ni comentarios al final. No pongas claves de API en `.env`.
No hay que configurar los ID de sitio: la instalación ya no depende de sus plantillas HTTP.

```bash
bash install.sh --check
```

Comprueba host, DNS, firewall, servicios, archivos existentes, certificados, paquete de LiveKit,
configuración candidata de Nginx y unidades systemd. Usa archivos temporales y no recarga servicios.
Si falla, corregí la causa antes de continuar. Si detecta otra instalación, **no borres sus archivos**.

```bash
bash install.sh --install
```

Repite las comprobaciones, guarda `nginx.conf` en `/root/bifrost-nginx.XXXXXXXX/` e imprime la ruta.
Conservala. Crea el usuario de servicio `livekit`, instala `/usr/local/bin/livekit-server` y genera
`/etc/livekit/bifrost.yaml`, `/etc/livekit/keys.yaml` y `/etc/livekit/bifrost.conf`.
Arranca `bifrost-livekit` con Supervisor y comprueba la respuesta local antes de conmutar Nginx.

**Cambio en Nginx:** reemplaza el `include` general de `sites-enabled/*` por `/etc/nginx/bifrost-http.conf`
y agrega `/etc/nginx/bifrost-stream.conf` fuera de `http`. Solo `stream` escucha en TCP 443. RTC llega
al proxy WebSocket en `127.0.0.1:8088` y de ahí a LiveKit en `127.0.0.1:7880`. TURN va a `127.0.0.1:5349`.
Los sitios siguen visibles en Forge para administrar los certificados, pero los cambios en sus bloques
HTTP y los sitios adicionales no se publican. No restaures el comodín mientras `stream` use 443.

## 3. Conectar y probar el juego

Configurá en el entorno **del servidor del juego** `LIVEKIT_URL=wss://<RTC_HOST>`, `LIVEKIT_API_KEY`
y `LIVEKIT_API_SECRET`. Las dos últimas corresponden al identificador y al valor de la entrada YAML
de `/etc/livekit/keys.yaml`. Transferilas por un canal privado. No las subas a Git, al cliente web ni a logs.
Aplicá la configuración del juego según su despliegue habitual.

Desde dos dispositivos en redes diferentes, comprobá la entrada, audio y vídeo bidireccionales y chat.
Probá también una conexión que requiera TURN. Una respuesta `OK` y dos certificados válidos no demuestran
que los medios circulen. Grabación, transcripción e informes se configuran en el juego y CMS8, no aquí.

## Mantenimiento y diagnóstico

Válido también para el Bifrost original:

```bash
sudo supervisorctl status bifrost-livekit
sudo nginx -t
sudo systemctl status bifrost-forge-tls.timer
sudo journalctl -u bifrost-forge-tls.service -n 30 --no-pager
```

El temporizador ejecuta el sincronizador tras 5 minutos y luego cada 15 minutos. Forge renueva los
certificados; el sincronizador compara rutas y huellas, y recarga Nginx solo si cambia la configuración.
Para forzar la sincronización tras comprobar Forge, en una ventana de mantenimiento:

```bash
sudo systemctl start bifrost-forge-tls.service
```

**Solo en instalaciones nuevas** con `/etc/livekit/bifrost.conf`: `sudo bash /usr/local/sbin/bifrost-forge-tls --check`
compara la configuración con Forge y verifica los certificados servidos y la respuesta RTC sin recargar.
En la versión original `--check` era una comprobación previa a la migración, no un diagnóstico actual.

- Si falla TLS, revisá los CNAME, el estado de ambos certificados en Forge, sus ID y las rutas activas.
- Si RTC no responde, revisá Supervisor y `/var/log/supervisor/bifrost-livekit.log`.
- Si conecta pero no hay audio o vídeo, revisá los puertos UDP y TCP en ambos firewalls y probá otra red.
- Después de cambios globales de Forge, verificá que Nginx no haya recuperado los listeners HTTPS de los sitios.

## Recuperación

Si falla la instalación normal después de aplicar cambios, el instalador intenta restaurar `nginx.conf`,
retirar las unidades y archivos nuevos y eliminar la cuenta recién creada. Si falla una renovación, el
sincronizador intenta restaurar el archivo `stream` anterior. No modifica los certificados de Forge.

Si se interrumpió el proceso o falló la restauración, no repitas la instalación. En una ventana de
mantenimiento, identificá la copia **de esa instalación**, verificá que los dos sitios de Forge sigan
válidos y conservá una copia de la configuración actual. Para volver al Nginx anterior de un servidor nuevo:

```bash
sudo systemctl disable --now bifrost-forge-tls.timer
sudo cp -p /root/bifrost-nginx.XXXXXXXX/nginx.conf /etc/nginx/nginx.conf
sudo nginx -t && sudo systemctl reload nginx
```

Reemplazá `XXXXXXXX` por el sufijo real. Si `nginx -t` falla, no recargues. Volver al Nginx de Forge
interrumpe las videollamadas y no desinstala LiveKit. No elimines las claves ni los archivos de Forge.
