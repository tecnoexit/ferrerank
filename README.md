# FerreRank portable — sistema de recomendación local para ferretería

Paquete **portable**: FerreRank (búsqueda + ranking + LLM local) corre completo desde
un pendrive en cualquier Windows 10/11 de 64 bits, **sin instalación, sin internet,
sin permisos de administrador y sin enviar datos del negocio a ningún servicio externo**.

Este repositorio contiene el **sistema** (app + scripts de arranque). Los dos
*runtimes* (llama.cpp con el modelo y PHP) **no se versionan acá** por tamaño:
GitHub bloquea archivos de +100 MB. Se copian manualmente a la unidad (abajo).

## Estructura esperada de la unidad (pendrive)

```
FERRERANK (D:)
├── inicio.bat          <- (este repo) doble click y listo
├── cierre.bat          <- (este repo) detiene solo lo que arrancó esta unidad
├── README.md           <- (este repo) esta documentacion
├── app\                <- (este repo) el sistema FerreRank completo
│   ├── index.php, config.php
│   ├── api\  assets\  lib\  scripts\
│   ├── data\           catalogo (productos.csv) + 19 cortes mensuales top-50
│   └── storage\        index.json pre-construido (661 KB)
├── llamacpu\           <- (NO versionado, copiar a mano) llama-server.exe + DLLs
│   └── gguf\LFM2.5-230M-BF16.gguf
└── php\                <- (NO versionado, copiar a mano) PHP 8.2 x64 NTS
    ├── php.exe  php.ini (ver abajo)
    └── ext\ (curl y mbstring habilitadas)
```

## Como armar la unidad desde cero

1. `git clone https://github.com/tecnoexit/ferrerank.git` → la raiz del pendrive
   (o descomprimir el ZIP del repo).
2. Copiar la carpeta `llamacpu\` con `llama-server.exe`, sus DLLs y el modelo
   `gguf\LFM2.5-230M-BF16.gguf` (~440 MB) en la raiz del pendrive.
   - Si cambias el nombre del archivo del modelo, ajustá también la línea
     `set "MODEL=..."` en `inicio.bat`.
3. Copiar una carpeta `php\` con PHP 8.2+ x64 NTS (por ejemplo, la de XAMPP o el ZIP
   oficial de windows.php.net). En su `php.ini` alcanzán estas líneas:
   ```ini
   extension = curl
   extension = mbstring
   ```
   `inicio.bat` fija `extension_dir` por línea de comandos, así que no hay rutas absolutas.
4. Listo: doble click en `inicio.bat`. La primera vez en cada PC Windows puede
   mostrar el aviso de SmartScreen ("Más información → Ejecutar de todos modos"):
   es por binarios sin firma digital, no por malware.

## Como usa FerreRank el LLM (para el tribunal)

El modelo NO recibe el histórico ni el catálogo: solo el mes, el rubro y el contexto
en lenguaje natural, y devuelve entre 3 y 8 palabras clave JSON (`{"terminos":[...]}`).
El backend luego:

1. **valida** cada término contra el vocabulario del índice (los inventos se descartan
   y se informan en `meta.llm_terms_dropped`);
2. **traduce** al léxico del catálogo con el mapa de sinónimos de `config.php`
   (`pintar` → pincel, aguarrás, thinner…);
3. **inyecta** esos términos a la búsqueda BM25 con peso 0,30 (la consulta original
   pesa 1,0; los sinónimos 0,55);
4. una **compuerta** por cobertura léxica evita consultar al modelo cuando las palabras
   del usuario ya cubren el catálogo.

Si el LLM está caído, lento o alucina: búsqueda con la consulta original. El ranking
final y los motivos son 100 % deterministas.

## Puertos

| Servicio | Puerto | Ventana |
|---|---|---|
| llama.cpp (loopback) | 127.0.0.1:18080 | "FerreRank LLM" (minimizada) |
| Servidor web PHP (loopback) | 127.0.0.1:18090 | "FerreRank Web" (minimizada) |

Se eligieron puertos altos no estándar a propósito para **no chocar** con un XAMPP o
un llama.cpp que ya corran en el PC anfitrión. `cierre.bat` mata únicamente los
procesos cuyo ejecutable vive en la unidad.

## Actualizar los datos del negocio

- Catálogo: `app\data\productos.csv` (UTF-8, separador `;`)
- Cortes mensuales: `app\data\resultados_reales_mes\top_50_<mes>_<año>.txt`
- Después: borrar `app\storage\index.json` y volver a correr `inicio.bat`
  (en la primera arranque se reconstruye el índice, unos segundos).

## Solucion de problemas rápida

- **"Falta la carpeta php / llamacpu / el modelo"** → la unidad quedó incompleta;
  ver los pasos 2 y 3 de arriba.
- **La página no carga** → abrir la ventana minimizada "FerreRank Web"; si muestra
  un puerto ocupado, cambiar `WEB_PORT` (y `LLAMA_PORT`) en `inicio.bat`.
- **"el LLM no respondió"** → aviso, no error: FerreRank sigue funcionando con
  búsqueda y ranking local sin expansión de términos.
- **USB 2.0 lento** → la carga del modelo desde la unidad puede tardar hasta 45 s.

## Notas

- El sistema versionado usa la configuración final evaluada en la tesis: peso
  estacional retirado del modo tendencias (`trending_seasonal_weight = 0`) y rol
  del LLM como extractor de vocabulario con validación y compuerta.
- Los experimentos de evaluación (ablación, alucinación sin datos, validación
  out-of-sample) viven en el repositorio principal de la tesis, no en este paquete.
