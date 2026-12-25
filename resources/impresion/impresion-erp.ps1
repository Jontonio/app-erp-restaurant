<#
Programa de impresion del ERP. Se deja abierto en la PC del local: pide los tickets al
servidor y los manda a la ticketera, por red o por Windows (USB).

Regla principal: antes de mandar un ticket lo anota en su diario (una carpeta con un
archivo por ticket). Si se corta la luz, la red o el programa, el diario dice si ese
ticket ya salio. Ante la duda no lo repite: el servidor lo muestra en "Revisar".

Instalar:  powershell -ExecutionPolicy Bypass -File impresion-erp.ps1 -Instalar -Servidor https://... -Token ...
Quitar:    powershell -ExecutionPolicy Bypass -File impresion-erp.ps1 -Desinstalar
#>
param(
    [string]$Servidor,
    [string]$Token,
    [switch]$Instalar,
    [switch]$Desinstalar,
    [string]$Carpeta = (Join-Path $env:LOCALAPPDATA 'ImpresionERP'),
    [int]$SegundosEntreConsultas = 2,
    [int]$SegundosDePausa = 10,
    [int]$SegundosDeConfirmacion = 15
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
# Con esto, .NET Framework no espera un permiso del servidor antes de enviar cada consulta.
[Net.ServicePointManager]::Expect100Continue = $false

$Configuracion = Join-Path $Carpeta 'configuracion.json'
$Diario = Join-Path $Carpeta 'diario'
$Registro = Join-Path $Carpeta 'registro.log'
$Acceso = Join-Path ([Environment]::GetFolderPath('Startup')) 'Impresion ERP.lnk'

function Write-Registro([string]$Texto) {
    $linea = '{0:yyyy-MM-dd HH:mm:ss}  {1}' -f (Get-Date), $Texto
    Write-Host $linea

    if ((Test-Path $Registro) -and (Get-Item $Registro).Length -gt 2MB) {
        Move-Item $Registro "$Registro.anterior" -Force
    }

    Add-Content -Path $Registro -Value $linea -Encoding UTF8
}

# Escribe en un archivo temporal, lo baja al disco y recien entonces lo pone en su lugar:
# un corte de luz deja el archivo anterior o el nuevo, nunca uno a medias.
function Save-Archivo([string]$Ruta, $Datos) {
    $temporal = "$Ruta.tmp"
    $bytes = [Text.Encoding]::UTF8.GetBytes(($Datos | ConvertTo-Json -Compress))
    $archivo = New-Object IO.FileStream($temporal, [IO.FileMode]::Create, [IO.FileAccess]::Write, [IO.FileShare]::None, 4096, [IO.FileOptions]::WriteThrough)
    try { $archivo.Write($bytes, 0, $bytes.Length); $archivo.Flush($true) } finally { $archivo.Dispose() }
    Move-Item $temporal $Ruta -Force
}

function Get-Anotacion([int]$Id) {
    $ruta = Join-Path $Diario "$Id.json"
    if (-not (Test-Path $ruta)) { return $null }
    try { return Get-Content $ruta -Raw -Encoding UTF8 | ConvertFrom-Json } catch { return [pscustomobject]@{ estado = 'iniciado' } }
}

function Set-Anotacion([int]$Id, [string]$Estado, [int]$TrabajoWindows = 0) {
    Save-Archivo (Join-Path $Diario "$Id.json") @{ estado = $Estado; trabajo = $TrabajoWindows }
}

function New-Resultado([string]$Resultado, [string]$Mensaje = $null) {
    return [pscustomobject]@{ Resultado = $Resultado; Mensaje = $Mensaje }
}

# --- Ticketera por red -------------------------------------------------------------

# Manda una pregunta y espera un byte. Devuelve -1 si la ticketera no contesta a tiempo;
# si se corto la conexion, lanza un error.
function Read-Respuesta($Flujo, [byte[]]$Pregunta, [int]$Milisegundos) {
    $Flujo.Write($Pregunta, 0, $Pregunta.Length)
    $Flujo.ReadTimeout = $Milisegundos

    try {
        $byte = $Flujo.ReadByte()
    } catch {
        $causa = $_.Exception.GetBaseException()
        if ($causa -is [Net.Sockets.SocketException] -and $causa.SocketErrorCode -eq 'TimedOut') { return -1 }
        throw
    }

    if ($byte -lt 0) { throw 'La ticketera cerro la conexion.' }
    return $byte
}

# Texto del problema, '' si esta lista, o $null si este modelo no sabe contestar.
function Get-ProblemaRed($Flujo) {
    $estado = Read-Respuesta $Flujo ([byte[]](0x10, 0x04, 0x01)) 1500
    if ($estado -lt 0) { return $null }
    $papel = Read-Respuesta $Flujo ([byte[]](0x10, 0x04, 0x04)) 1500
    if ($papel -ge 0 -and ($papel -band 0x60)) { return 'La ticketera no tiene papel.' }
    if ($estado -band 0x08) { return 'La ticketera esta en pausa: revisa la tapa y el papel.' }
    return ''
}

function Send-PorRed($Trabajo, [byte[]]$Contenido) {
    $equipo, $puerto = $Trabajo.destino -split ':', 2
    if (-not $puerto) { $puerto = 9100 }
    $cliente = New-Object Net.Sockets.TcpClient

    try {
        try {
            $conexion = $cliente.ConnectAsync($equipo, [int]$puerto)
            if (-not $conexion.Wait(3000)) { throw 'sin respuesta' }
            $flujo = $cliente.GetStream()
            $flujo.WriteTimeout = 10000
            $problema = Get-ProblemaRed $flujo
        } catch {
            return New-Resultado 'fallo' "No se encuentra la ticketera en $($Trabajo.destino)."
        }

        if ($problema) { return New-Resultado 'fallo' $problema }

        # Desde aqui, cualquier corte deja la duda de si el papel salio.
        Set-Anotacion $Trabajo.id 'iniciado'

        try {
            $flujo.Write($Contenido, 0, $Contenido.Length)
            $flujo.Flush()

            if ($null -eq $problema) {
                # Este modelo no confirma: basta con que haya recibido todo.
                $cliente.Client.Shutdown([Net.Sockets.SocketShutdown]::Send)
                Start-Sleep -Milliseconds 500
            } else {
                # Contesta esta pregunta cuando ya proceso todo lo anterior.
                $listo = Read-Respuesta $flujo ([byte[]](0x1D, 0x72, 0x01)) ($SegundosDeConfirmacion * 1000)

                # Algunos modelos no la conocen: se acepta si siguen en linea y con papel.
                if ($listo -lt 0 -and (Get-ProblemaRed $flujo) -ne '') {
                    return New-Resultado 'dudoso' 'La ticketera dejo de responder mientras imprimia.'
                }
            }
        } catch {
            return New-Resultado 'dudoso' 'Se corto la conexion mientras imprimia.'
        }

        Set-Anotacion $Trabajo.id 'impreso'
        return New-Resultado 'impreso'
    } finally {
        $cliente.Close()
    }
}

# --- Ticketera instalada en Windows (USB) ------------------------------------------

Add-Type -TypeDefinition @"
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;

public static class ImpresoraCruda
{
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct Documento { public string Nombre; public string Salida; public string Tipo; }

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern bool OpenPrinterW(string nombre, out IntPtr impresora, IntPtr opciones);
    [DllImport("winspool.drv", SetLastError = true)]
    private static extern bool ClosePrinter(IntPtr impresora);
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    private static extern int StartDocPrinterW(IntPtr impresora, int nivel, ref Documento documento);
    [DllImport("winspool.drv", SetLastError = true)]
    private static extern bool EndDocPrinter(IntPtr impresora);
    [DllImport("winspool.drv", SetLastError = true)]
    private static extern bool WritePrinter(IntPtr impresora, byte[] datos, int largo, out int escritos);
    [DllImport("winspool.drv", SetLastError = true)]
    private static extern bool AbortPrinter(IntPtr impresora);

    /// Entrega los bytes tal cual a la cola de Windows y devuelve el numero de trabajo.
    public static int Enviar(string nombre, string titulo, byte[] datos)
    {
        IntPtr impresora;
        if (!OpenPrinterW(nombre, out impresora, IntPtr.Zero)) throw new Win32Exception(Marshal.GetLastWin32Error());

        try
        {
            Documento documento = new Documento { Nombre = titulo, Salida = null, Tipo = "RAW" };
            int trabajo = StartDocPrinterW(impresora, 1, ref documento);
            if (trabajo <= 0) throw new Win32Exception(Marshal.GetLastWin32Error());

            int escritos;
            if (!WritePrinter(impresora, datos, datos.Length, out escritos) || escritos != datos.Length || !EndDocPrinter(impresora))
            {
                int error = Marshal.GetLastWin32Error();
                AbortPrinter(impresora);
                throw new Win32Exception(error);
            }

            return trabajo;
        }
        finally { ClosePrinter(impresora); }
    }
}
"@

# Windows guarda el ticket en su propia cola y lo imprime cuando vuelve la ticketera: no
# se manda otra vez, solo se espera a que salga de esa cola.
function Wait-Windows($Trabajo, [int]$Numero, [int]$Segundos) {
    $limite = (Get-Date).AddSeconds($Segundos)

    do {
        $pendiente = @(Get-PrintJob -PrinterName $Trabajo.destino | Where-Object { $_.Id -eq $Numero })

        if ($pendiente.Count -eq 0 -or "$($pendiente[0].JobStatus)" -match 'Printed|Complete') {
            Set-Anotacion $Trabajo.id 'impreso'
            return New-Resultado 'impreso'
        }

        Start-Sleep -Milliseconds 300
    } while ((Get-Date) -lt $limite)

    return New-Resultado 'espera' 'Windows lo tiene en su cola: revisa que la ticketera este encendida y con papel.'
}

function Send-PorWindows($Trabajo, [byte[]]$Contenido) {
    try {
        $impresora = Get-CimInstance Win32_Printer | Where-Object { $_.Name -eq $Trabajo.destino }
    } catch {
        return New-Resultado 'fallo' 'Windows no responde sobre sus impresoras.'
    }

    if ($null -eq $impresora) { return New-Resultado 'fallo' "Windows no tiene una impresora llamada '$($Trabajo.destino)'." }
    if ($impresora.WorkOffline -or $impresora.PrinterStatus -eq 7) { return New-Resultado 'fallo' 'La ticketera esta apagada o desconectada.' }

    Set-Anotacion $Trabajo.id 'iniciado'

    try {
        $numero = [ImpresoraCruda]::Enviar($Trabajo.destino, "ERP $($Trabajo.id)", $Contenido)
    } catch {
        return New-Resultado 'dudoso' 'Windows no acepto el ticket completo.'
    }

    Set-Anotacion $Trabajo.id 'en_windows' $numero
    return Wait-Windows $Trabajo $numero $SegundosDeConfirmacion
}

# --- Trato con el servidor ---------------------------------------------------------

function Invoke-Servidor([string]$Ruta, $Datos) {
    $cuerpo = [Text.Encoding]::UTF8.GetBytes(($Datos | ConvertTo-Json -Compress))
    return Invoke-RestMethod -Method Post -Uri "$script:Servidor/api/impresion/$Ruta" -Body $cuerpo -ContentType 'application/json; charset=utf-8' `
        -Headers @{ Authorization = "Bearer $script:Token"; Accept = 'application/json' } -TimeoutSec 20
}

function Invoke-Ticket($Trabajo) {
    $anotacion = Get-Anotacion $Trabajo.id

    # El servidor lo vuelve a entregar porque no recibio la respuesta anterior.
    if ($null -ne $anotacion) {
        if ($anotacion.estado -eq 'impreso') { return New-Resultado 'impreso' }

        if ($anotacion.estado -eq 'en_windows') {
            try { return Wait-Windows $Trabajo $anotacion.trabajo 1 } catch { return New-Resultado 'espera' 'Windows no responde sobre su cola de impresion.' }
        }

        return New-Resultado 'dudoso' 'El programa se cerro mientras imprimia.'
    }

    $contenido = [Convert]::FromBase64String($Trabajo.contenido)
    if ($Trabajo.conexion -eq 'red') { return Send-PorRed $Trabajo $contenido }
    return Send-PorWindows $Trabajo $contenido
}

function Start-Programa {
    $pausas = @{}
    $anotado = @{}
    $conectado = $null

    while ($true) {
        try {
            $ahora = Get-Date
            foreach ($id in @($pausas.Keys)) { if ($pausas[$id] -le $ahora) { $pausas.Remove($id) } }

            $respuesta = Invoke-Servidor 'trabajos' @{ equipo = $script:Equipo; omitir = @($pausas.Keys) }

            if ($conectado -ne $true) { Write-Registro "Conectado a $script:Servidor."; $conectado = $true }

            foreach ($trabajo in @($respuesta.trabajos)) {
                if ($null -eq $trabajo) { continue }

                # Ya fallo en esta vuelta: ni se intenta, y los demas tickets esperan su turno.
                if ($pausas.ContainsKey($trabajo.impresora)) {
                    if ($null -eq (Get-Anotacion $trabajo.id)) {
                        Invoke-Servidor "trabajos/$($trabajo.id)" @{ equipo = $script:Equipo; resultado = 'fallo'; error = 'Espera a que la ticketera vuelva a responder.' } | Out-Null
                    }
                    continue
                }

                $resultado = Invoke-Ticket $trabajo

                # Una ticketera apagada toda la noche no debe llenar el registro.
                $linea = '{0} | {1} | {2} {3}' -f $trabajo.id, $trabajo.titulo, $resultado.Resultado, $resultado.Mensaje
                if ($anotado[$trabajo.impresora] -ne $linea) { Write-Registro $linea; $anotado[$trabajo.impresora] = $linea }

                if ($resultado.Resultado -ne 'impreso') { $pausas[$trabajo.impresora] = (Get-Date).AddSeconds($SegundosDePausa) }

                Invoke-Servidor "trabajos/$($trabajo.id)" @{ equipo = $script:Equipo; resultado = $resultado.Resultado; error = $resultado.Mensaje } | Out-Null
            }

            Start-Sleep -Seconds $SegundosEntreConsultas
        } catch {
            $codigo = 0
            if ($_.Exception -is [Net.WebException] -and $_.Exception.Response) { $codigo = [int]$_.Exception.Response.StatusCode }

            if ($conectado -ne $false) {
                if ($codigo -eq 401) {
                    Write-Registro 'La clave ya no es valida. Genera otra en Impresoras y vuelve a instalar.'
                } else {
                    Write-Registro "Sin conexion con el servidor, se reintenta solo. $($_.Exception.Message)"
                }
                $conectado = $false
            }

            Start-Sleep -Seconds $(if ($codigo -eq 401) { 30 } else { 5 })
        }
    }
}

# --- Inicio ------------------------------------------------------------------------

if ($Desinstalar) {
    Remove-Item $Acceso, $Configuracion -Force -ErrorAction SilentlyContinue
    Write-Host 'Listo: el programa ya no se abrira con Windows. Cierra su ventana si sigue abierta.'
    return
}

New-Item -ItemType Directory -Force $Diario | Out-Null

if ($Instalar) {
    if (-not $Servidor -or -not $Token) { throw 'Faltan -Servidor y -Token. Copia el comando completo desde la pantalla Impresoras.' }

    # Reinstalar conserva la identidad del equipo, y con ella su diario.
    $equipo = [guid]::NewGuid().ToString()
    if (Test-Path $Configuracion) { $equipo = (Get-Content $Configuracion -Raw -Encoding UTF8 | ConvertFrom-Json).equipo }

    # La clave queda cifrada: solo la lee este usuario de Windows en esta PC.
    $cifrada = ConvertTo-SecureString $Token -AsPlainText -Force | ConvertFrom-SecureString
    Save-Archivo $Configuracion @{ servidor = $Servidor.TrimEnd('/'); token = $cifrada; equipo = $equipo }

    $copia = Join-Path $Carpeta 'impresion-erp.ps1'
    if ($PSCommandPath -ne $copia) { Copy-Item $PSCommandPath $copia -Force; Unblock-File $copia }

    $enlace = (New-Object -ComObject WScript.Shell).CreateShortcut($Acceso)
    $enlace.TargetPath = 'powershell.exe'
    $enlace.Arguments = "-NoProfile -ExecutionPolicy Bypass -File `"$copia`""
    $enlace.WindowStyle = 7
    $enlace.Save()
    Start-Process $Acceso
    Write-Host 'Instalado. El programa queda minimizado y se abrira solo al entrar a Windows.'
    return
}

if (-not (Test-Path $Configuracion)) { throw 'Falta instalar: copia el comando desde la pantalla Impresoras.' }

# Dos programas a la vez con el mismo diario podrian repetir un ticket.
$nombreUnico = 'ImpresionERP-' + [BitConverter]::ToString([Security.Cryptography.MD5]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($Carpeta.ToLowerInvariant())))
$unico = New-Object Threading.Mutex($false, $nombreUnico)
try { $libre = $unico.WaitOne(0) } catch [Threading.AbandonedMutexException] { $libre = $true }
if (-not $libre) { Write-Host 'El programa de impresion ya esta abierto.'; return }

$datos = Get-Content $Configuracion -Raw -Encoding UTF8 | ConvertFrom-Json
$script:Servidor = $datos.servidor
$script:Equipo = $datos.equipo
$script:Token = (New-Object Management.Automation.PSCredential 'x', (ConvertTo-SecureString $datos.token)).GetNetworkCredential().Password

# El servidor no vuelve a entregar tickets terminados: su anotacion vieja ya no sirve.
Get-ChildItem $Diario -Filter *.json | Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-60) } | Remove-Item -Force

$Host.UI.RawUI.WindowTitle = 'Impresion ERP - no cerrar'
Write-Registro 'Programa de impresion abierto.'
Start-Programa
