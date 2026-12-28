<?php

namespace App\Console\Commands;

use App\Models\Medico;
use App\Models\TurnoMedico;
use App\Services\WhatsappService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class EnviarCuadroMensualWhatsapp extends Command
{
    protected $signature = 'turnos:cuadro-mensual-whatsapp {--dry-run : Solo muestra los mensajes, no los envía}';

    protected $description = 'El día 1 de cada mes envía a cada médico, por WhatsApp individual, el listado completo de sus turnos asignados ese mes';

    // Códigos que representan turno efectivamente trabajado (igual criterio que el resumen diario).
    private const CODIGOS_TRABAJADOS = ['M', 'T', 'MT', 'N', 'TN', 'MTN', 'MN'];

    public function handle(): int
    {
        $hoy  = Carbon::today();
        $mes  = $hoy->month;
        $anio = $hoy->year;

        $medicos = Medico::where('activo', true)->orderBy('nombre')->get();

        if ($medicos->isEmpty()) {
            $this->info('No hay médicos activos registrados.');
            return self::SUCCESS;
        }

        $enviados = 0;
        $omitidos = 0;

        foreach ($medicos as $medico) {
            $turnos = TurnoMedico::with('uci')
                ->where('medico_id', $medico->id)
                ->whereYear('fecha', $anio)
                ->whereMonth('fecha', $mes)
                ->where('fue_laborado', true)
                ->whereNotIn('estado_turno', ['no_asistido', 'cancelado', 'descubierto'])
                ->whereIn('codigo_turno', self::CODIGOS_TRABAJADOS)
                ->get()
                ->filter(fn (TurnoMedico $t) => $t->uci)
                ->sortBy(fn (TurnoMedico $t) => $t->fecha);

            if ($turnos->isEmpty()) {
                $omitidos++;
                continue;
            }

            $nombreMes = $hoy->locale('es')->translatedFormat('F');
            $lineas = [
                "🗓️ Hola {$medico->nombre}, este es tu cuadro de turnos de " . ucfirst($nombreMes) . " {$anio}:",
                '',
            ];

            $totalHoras = 0;
            foreach ($turnos as $t) {
                $fecha = Carbon::parse($t->fecha)->locale('es')->translatedFormat('D d/m');
                $lineas[] = "- {$fecha}: {$t->uci->nombre} ({$t->codigo_turno})";
                $totalHoras += (float) $t->horas_total;
            }

            $lineas[] = '';
            $lineas[] = "Total: {$turnos->count()} turno(s), {$totalHoras}h programadas.";
            $lineas[] = 'Si ves algún error en tu cuadro, repórtalo cuanto antes en la aplicación.';

            $mensaje = implode("\n", $lineas);

            if ($this->option('dry-run')) {
                $this->line("=== {$medico->nombre_completo} ===");
                $this->line($mensaje);
                $this->line('');
                $enviados++;
                continue;
            }

            $ok = WhatsappService::notificarMedico($medico, $mensaje);
            $ok ? $enviados++ : $omitidos++;
        }

        $this->info("Cuadros mensuales: {$enviados} enviado(s)/mostrado(s), {$omitidos} omitido(s) (sin turnos o sin WhatsApp habilitado).");

        return self::SUCCESS;
    }
}
