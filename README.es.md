# Mapin

Un grafo de código consultable para aplicaciones Laravel: inyección de dependencias, bindings del
contenedor, rutas, vistas, relaciones de Eloquent, documentación en Markdown y llamadas de
JavaScript a rutas, conectados de una forma que una herramienta genérica basada en tree-sitter no
puede ver.

[English](README.md) | [Español](README.es.md)

## Por qué

Las herramientas genéricas de grafo de código solo ven lo que es visible en la sintaxis de un
único archivo. La mayor parte del cableado que realmente importa en una aplicación Laravel real
sucede a través del contenedor, a través de strings (`route('nombre')`, `view('nombre')`) y a
través de convenciones (`hasMany`, `$listen`, `Route::get`), nada de lo cual un parser basado
solo en sintaxis llega a ver. Medido sobre una aplicación real de unos 900 archivos PHP, un
extractor genérico basado en tree-sitter capturó llamadas estáticas y nada más: cero edges de
inyección de dependencias, `new`, llamadas a métodos, rutas, vistas, includes de Blade o
relaciones de Eloquent. Mapin existe para cubrir exactamente esa brecha, tanto para un agente de
IA que pregunta "qué se rompe si cambio esto" por MCP, como para un desarrollador que pregunta lo
mismo desde la CLI, y para decir honestamente cuando no lo sabe: `found: false` con sugerencias
etiquetadas como tales, nunca una coincidencia parecida disfrazada de respuesta real.

## Requisitos

- PHP 8.2 o superior
- Laravel 11.45+, 12, o 13
- `ext-pdo` y `ext-sqlite3` (incluidas con PHP en casi cualquier instalación)

El suite de tests corre en cada combinación de esas versiones: PHP 8.2 a 8.4 contra Laravel 11, 12 y
13 (Laravel 13 pide PHP 8.3 o superior). El servidor MCP sale de `laravel/mcp` 1.x estable, que
Composer trae solo.

## Instalación

```bash
composer require nexvia-solutions/mapin --dev
```

Nada más: no hace falta tocar `minimum-stability` ni agregar ningún repositorio.

El service provider se registra automáticamente (auto-discovery de paquetes de Laravel). Publicá
la configuración si querés cambiar los valores por defecto (paths indexados, ubicación del
storage, el driver LLM de la capa semántica, el percentil de hub de detección de comunidades):

```bash
php artisan vendor:publish --tag=mapin-config
```

## Para empezar

```bash
# Construir el grafo - completo la primera vez, incremental (por hash de contenido) después
php artisan mapin:build --full

# Preguntar algo
php artisan mapin:find BookController
php artisan mapin:find 'BookController::store'
php artisan mapin:route books.store
php artisan mapin:screen 'Ventas > Pedidos'      # lo que ve el usuario: camino del menú, módulo, permisos, vista, controller
php artisan mapin:skeleton 'Ventas > Pedidos'    # lo mismo, más cada campo y botón, a dónde llevan, y una huella
php artisan mapin:effects orders.store            # qué hace guardar: escrituras, eventos, mails, redirects, mensajes, y cuándo
php artisan mapin:impact 'method:App\Services\Billing::charge'

# Cualquier tool de la lista completa, siempre en JSON
php artisan mapin:query hubs --arg=limit=10 --json

# Chequeo de salud antes de apuntar un cliente
php artisan mapin:doctor
```

`find` acepta cualquier nombre exacto con el que se conoce algo: una clase (nombre corto, FQCN o sus
últimos segmentos de namespace), `Class::method`, el nombre o la URI de una ruta, un alias de
middleware como `module.access`, el nombre de una tabla o vista, o un comando de Artisan como
`emails:send`. Cada resultado trae `matched_by`, la regla con la que se encontró. Un nombre parcial
no cuenta: devuelve `found: false` con sugerencias, o se usa `--fuzzy`.

El primer build también indexa el framework que está en `vendor/`, así que en una app recién creada
tarda menos de un minuto y llega a unos 500 MB de memoria. El límite por defecto de PHP en la CLI es
128M, por eso `mapin:build` sube su propio límite a 1G durante esa corrida. Nunca baja un límite, y
dentro de un container con límite de memoria se queda por debajo de la mitad. Con
`MAPIN_MEMORY_LIMIT` lo cambiás (`2G` para un código muy grande) o, con `null`, dejás el límite de
PHP como está.

`mapin:doctor` marca con `✓` un chequeo que pasó, con `✗` uno que falló y con `?` uno que no puede
responder. El `?` habitual es `graph_staleness` cuando git no devuelve un commit HEAD para el
proyecto (no es un repositorio, o es un container cuyo usuario no es dueño del checkout): no hace
fallar el código de salida, y nunca dice «current» sin haber comparado dos commits. El
`unresolved_ratio` cuenta solo tus archivos; el framework de `vendor/` queda afuera, y el número de
todo el grafo viene al lado como `all_files` en `--json`.

Todos los comandos soportan `--json`. Toda respuesta lleva un bloque `graph` que reporta qué tan
desactualizada podría estar (el commit contra el que se construyó el grafo, y cuántos archivos
cambiaron desde entonces) - nunca una suposición silenciosa sobre qué tan vigente es la respuesta.

Mantener el grafo al día es opcional, no automático - corré esto una vez por checkout para
reconstruirlo en segundo plano después de cada commit y merge:

```bash
php artisan mapin:install-hooks
# ¿corre detrás de Docker en vez de PHP directo en el host?
php artisan mapin:install-hooks --command="docker exec <container> php artisan mapin:build"
```

## Usalo desde Claude Code, Cursor, o cualquier cliente MCP

```bash
php artisan mapin:mcp
```

levanta un servidor MCP por stdio que expone cada consulta como una tool, corriendo exactamente el
mismo código que usa la CLI - una respuesta por MCP y una respuesta de `mapin:query` a la misma
pregunta nunca difieren. Ver [docs/MCP.md](docs/MCP.md) para la configuración del cliente
(`.mcp.json` de Claude Code, `.cursor/mcp.json` de Cursor, incluida la variante con `docker exec`
para una aplicación en containers).

## Proyectos que no son una app Laravel

El host independiente de `host/` corre Mapin sobre un proyecto sin arrancarlo: un código en Node u
otro que no es Laravel, o una app Laravel que preferís no levantar solo para indexarla. Lee los
archivos del proyecto, guarda el grafo al lado (o donde le digas) y ofrece las mismas herramientas
de CLI y MCP, desde una imagen Docker o con un `composer install` común. Las rutas y los bindings
del contenedor necesitan la app arrancada, así que un grafo armado así no los tiene. Ver
[docs/HOST.md](docs/HOST.md) (en inglés).

## Usar Mapin con Laravel Boost

Boost le cuenta a tu agente qué tiene tu app. Mapin le cuenta qué depende de qué, antes de que toque
nada. Están pensados para usarse juntos.

[Laravel Boost](https://laravel.com/docs/boost) le da al agente la versión de tu app, el esquema,
los logs, la configuración y la documentación. No rastrea quién llama a qué, el impacto de un
cambio ni los bindings del contenedor, que es la parte que cubre Mapin. Mapin trae una skill para
agentes que Boost descubre solo:

```bash
composer require laravel/boost nexvia-solutions/mapin --dev
php artisan boost:install
```

`boost:install` lista Mapin en "Which third-party AI guidelines/skills would you like to install?",
así que elegilo ahí. `php artisan boost:list-skills` muestra `mapin` entre las skills, y la copia
instalada queda en la carpeta de skills de tu agente (`.claude/skills/mapin/` para Claude Code).
Con `-n` Boost instala solo lo que `boost.json` ya tiene anotado, así que agregá antes
`"packages": ["nexvia-solutions/mapin"]`. La skill le dice al agente cuándo recurrir al grafo
(antes de editar o borrar un símbolo, para ver quién lo usa y qué se rompe) y cómo leer un
`found: false`. Boost solo toma skills de los paquetes que tu proyecto requiere directamente, que
es lo que hace `composer require --dev`.

Boost registra su propio servidor MCP. El de Mapin es un segundo servidor, que se agrega de la
forma habitual (ver arriba y [docs/MCP.md](docs/MCP.md)).

## Qué construye

- **PHP**: clases, métodos, funciones, llamadas, `new`, inyección por constructor y por método,
  bindings del contenedor, relaciones de Eloquent, mapeo de tabla (`$table` y convención),
  migraciones, jobs y eventos despachados, listeners, observers, comandos programados.
- **Rutas y vistas**: cada ruta registrada hacia su handler y middleware, includes de Blade,
  componentes, y llamadas a `route()`/`view()` tanto desde PHP como desde Blade.
- **Pantallas, menú, módulos y permisos** (la capa funcional): cada ruta GET que renderiza una
  vista pasa a ser una `screen`, con el título deducido de su vista. La aplicación aporta su menú
  de navegación (`MenuProvider`) y sus módulos (`AccessProvider`); el middleware `can:` y
  `permission:` de Spatie se lee de entrada. Ver [docs/EXTENDING.md](docs/EXTENDING.md).
- **Campos y acciones de cada pantalla**: los inputs, selects, casillas, componentes Blade
  (`<x-input>`, `<x-form.select>`), botones y formularios de la vista de una pantalla y de cada
  vista que incluye, cada uno con la etiqueta que la página le ata (`for`, un `<label>` que lo
  envuelve, `aria-label`, el `label` de un componente), si es obligatorio, placeholder, ayuda
  (`data-help`), opciones y la pestaña o tarjeta donde está, y la ruta a la que va cada botón o
  formulario (también la de un botón cuyo script la lee de un `data-url="{{ route('...') }}"`).
  Las etiquetas que son claves de traducción se resuelven contra tus archivos de idioma,
  en el idioma que elijas. `mapin:skeleton` junta todo eso, más el camino del menú, el acceso y las
  pantallas vecinas, en un único documento determinístico con una huella, para redactar o chequear
  la ficha de una pantalla. No llama a ningún modelo. Una etiqueta que solo está *cerca* de un campo
  se informa como tal y nunca se usa como su etiqueta.
- **Qué pasa al guardar**: `mapin:effects` dice qué hace una ruta cuando corre: los modelos y
  tablas que escribe, los eventos, jobs, listeners y observers que despierta, los mails,
  notificaciones y llamadas HTTP salientes, a dónde redirige y los mensajes que lee el usuario
  después, cada uno con las condiciones bajo las que corre (`if`, `else`, `catch`, un loop) y
  primero lo que pasa siempre. El esqueleto de una pantalla trae la misma respuesta para cada botón
  que guarda (`on_save`).
- **Markdown**: un nodo `doc`/`section` por archivo y encabezado, links entre docs, y menciones a
  una clase, ruta, tabla, vista o archivo conocidos - los nombres cortos ambiguos quedan en
  `unresolved`, nunca una adivinanza.
- **JavaScript**: llamadas `fetch`/`axios`/`$.ajax` de jQuery (y clientes hechos con
  `axios.create()`), unidas a la ruta que piden por URL y verbo. La URL puede ser literal o armada
  en el archivo (`` `/books/${id}` ``, una constante del archivo); lo que solo se sabe en tiempo de
  ejecución se une a un parámetro de la ruta. El `baseURL` de un cliente se pone delante de las URL
  que llama.
- **Rutas de Express**: las rutas de una API de Node hecha con Express, armadas a través de los
  routers que monta, con los middleware que tiene delante cada una en el orden en que Express los
  corre, la función que la atiende (escrita ahí, importada o pasada por un envoltorio como
  `wrap(fn)`) y los controles que hace un middleware que es una llamada
  (`requireRight('manage_staff')`) cuando el proyecto los declara. Una ruta que el código no
  registra en Express se puede declarar. `route`, `access` y las llamadas del navegador andan sobre
  ellas igual que sobre las de Laravel.
- **Símbolos de JavaScript y TypeScript**: las funciones, clases y métodos de cada módulo, sus
  `require`, `import` y exports en los dos sistemas de módulos, y las llamadas entre ellos de un
  archivo a otro (a través de un barrel, un import por default, `this`, `super`, un método
  heredado), así `callers` e `impact` responden para JS como para PHP. Los tests quedan marcados y
  fuera de `callers` e `impact` salvo que los pidas (`--include-tests`). TypeScript se lee cuando
  Node 22.13 o más nuevo le saca los tipos; sin Node esos archivos se saltean con un aviso.
- **Análisis**: detección de comunidades con Louvain y grado de hub/bridge sobre el grafo de
  llamadas e inyecciones, corrido a demanda (`mapin:communities`), nunca durante un build normal.
- **Documentación semántica** (opcional, `mapin:docs --with-llm`): conceptos y relaciones entre
  ellos, extraídos solo del texto de las secciones Markdown - nunca del código PHP, y nunca sin el
  flag. Local por defecto (`NullClient`); viene un driver de proveedor (Ollama).
- **Consultas sin respuesta** (`mapin:misses`): cada consulta que devolvió `found: false` queda
  registrada localmente, exportable a un archivo JSONL dentro de tu propio proyecto para que un
  equipo revise juntos los gaps reales. Puramente local - nunca una llamada de red, para ninguna
  instalación.
- **Warnings de build** (`mapin:warnings`): cada archivo que falla al parsear o compilar durante un
  build (nunca aborta el build en sí) queda registrado de la misma forma, una fila por problema
  distinto en vez de una por cada build en que se repite - exportable al mismo tipo de archivo
  JSONL, puramente local.

Cada tool de consulta está listada en [docs/MCP.md](docs/MCP.md); el contrato de comportamiento
completo, cada tipo de nodo y edge, y el razonamiento detrás de cada decisión de diseño viven en
[SPEC.md](SPEC.md) (en inglés).

## Límites que este paquete se autoimpone

- Nunca manda código a un LLM sin el flag explícito `--with-llm`, y ni siquiera ahí manda otra cosa
  que texto de secciones Markdown - nunca código PHP.
- Nunca escribe fuera de su propio directorio de storage configurado (`storage/mapin/` por
  defecto). Ningún archivo en la raíz de tu proyecto, ninguna edición a tu `.gitignore`.
- Nunca ejecuta la lógica de negocio de tu aplicación: bootear el kernel para leer el router y el
  contenedor es hasta donde llega.
- Nunca responde con una coincidencia aproximada sin decirlo.

La lista completa, con el razonamiento detrás de cada punto, está en
[SPEC.md sección 13](SPEC.md).

## Documentación

- [docs/MCP.md](docs/MCP.md) - configuración del servidor MCP y la lista completa de tools
- [docs/EXTENDING.md](docs/EXTENDING.md) - cómo agregar tu propio extractor o tool de consulta
- [docs/HOST.md](docs/HOST.md) - el host independiente: Mapin sobre un proyecto sin arrancarlo
- [SPEC.md](SPEC.md) - la especificación completa (en inglés): modelo del grafo, cada extractor y
  regla de resolución, el contrato de las queries, y un relato fase por fase de qué se construyó,
  qué se verificó contra una aplicación real, y cada bug real encontrado en el camino
- [CONTRIBUTING.md](CONTRIBUTING.md) - setup de desarrollo, cómo correr el suite de tests, estilo
  de código

## Licencia

MIT. Ver [LICENSE](LICENSE).
