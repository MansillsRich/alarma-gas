#!/usr/bin/env python3
"""
Simulador de la ESP32 de la alarma de gas.

Publica en EMQX los mismos mensajes que envía la placa, para probar el
dashboard sin tener el hardware armado. Repite este escenario:
  calentamiento -> normal -> fuga de gas (se cierra la llave) -> gas normal
  -> rearme (se abre la llave) -> normal ...

Instalación (una vez):   pip3 install paho-mqtt
Uso:
  python3 herramientas/simular_esp32.py --clave LA_CLAVE_DE_tester
  python3 herramientas/simular_esp32.py --host 18.117.23.5 --usuario tester --clave ... --fuga-cada 60
"""

import argparse
import json
import random
import sys
import time

try:
    import paho.mqtt.client as mqtt
except ImportError:
    sys.exit("Falta la biblioteca paho-mqtt. Instálala con:  pip3 install paho-mqtt")


def crear_cliente(id_cliente):
    # paho-mqtt 2.x pide indicar la versión de callbacks; 1.x no la conoce.
    try:
        return mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=id_cliente)
    except AttributeError:
        return mqtt.Client(client_id=id_cliente)


def main():
    parser = argparse.ArgumentParser(description="Simula la ESP32 de la alarma de gas.")
    parser.add_argument("--host", default="18.117.23.5", help="IP o nombre del broker EMQX")
    parser.add_argument("--puerto", type=int, default=1883)
    parser.add_argument("--usuario", default="tester", help="usuario MQTT creado en EMQX")
    parser.add_argument("--clave", required=True, help="clave de ese usuario")
    parser.add_argument("--equipo", default="esp32-01", help="ID del equipo (aparece en el dashboard)")
    parser.add_argument("--intervalo", type=float, default=2.0, help="segundos entre mensajes")
    parser.add_argument("--umbral", type=int, default=1800)
    parser.add_argument("--fuga-cada", type=int, default=60, help="segundos entre una fuga y la siguiente")
    parser.add_argument("--fuga-dura", type=int, default=12, help="segundos que dura cada fuga")
    parser.add_argument("--rearme-tras", type=int, default=12, help="segundos tras la fuga hasta el rearme")
    args = parser.parse_args()

    topico = "alarma-gas/%s/telemetria" % args.equipo
    cliente = crear_cliente(args.equipo + "-simulador")
    cliente.username_pw_set(args.usuario, args.clave)

    print("Conectando a %s:%d como '%s'..." % (args.host, args.puerto, args.usuario))
    try:
        cliente.connect(args.host, args.puerto, keepalive=30)
    except OSError as error:
        sys.exit("No se pudo conectar: %s. Revisa la IP y que el puerto 1883 esté abierto en Lightsail." % error)
    cliente.loop_start()
    time.sleep(1.5)
    if not cliente.is_connected():
        sys.exit("EMQX rechazó la conexión. Revisa el usuario y la clave en Access Control > Authentication.")
    print("Conectado. Publicando en '%s' cada %.0f s (Ctrl+C para detener).\n" % (topico, args.intervalo))

    inicio = time.time()
    temperatura = 21.5
    humedad = 55.0
    gas = 380
    alarma = False
    valvula_cerrada = False
    histeresis = 150
    calentamiento = 6

    try:
        while True:
            t = time.time() - inicio
            calentando = t < calentamiento
            ciclo = (t - calentamiento) % args.fuga_cada if not calentando else 0
            hay_fuga = (not calentando) and 20 <= ciclo < 20 + args.fuga_dura

            objetivo = 2700 if hay_fuga else 380
            gas += (objetivo - gas) * (0.55 if hay_fuga else 0.35) + random.uniform(-30, 30)
            gas = int(max(0, min(4095, gas)))
            temperatura += random.uniform(-0.15, 0.15) + (0.08 if hay_fuga else -0.01)
            temperatura = max(18.0, min(35.0, temperatura))
            humedad = max(35.0, min(80.0, humedad + random.uniform(-0.4, 0.4)))

            # Misma lógica que el firmware
            if not calentando:
                if not alarma and gas >= args.umbral:
                    alarma = True
                    valvula_cerrada = True
                elif alarma and gas < args.umbral - histeresis:
                    alarma = False
            rearme = 20 + args.fuga_dura + args.rearme_tras
            if valvula_cerrada and not alarma and ciclo >= rearme:
                valvula_cerrada = False

            mensaje = {
                "gas": gas,
                "umbral": args.umbral,
                "temp": round(temperatura, 1),
                "hum": round(humedad, 1),
                "valvula": "cerrada" if valvula_cerrada else "abierta",
                "alarma": 1 if alarma else 0,
                "calentando": 1 if calentando else 0,
                "uptime": int(t),
            }
            texto = json.dumps(mensaje, separators=(",", ":"))
            cliente.publish(topico, texto)
            print(texto)
            time.sleep(args.intervalo)
    except KeyboardInterrupt:
        print("\nSimulación detenida.")
    finally:
        cliente.loop_stop()
        cliente.disconnect()


if __name__ == "__main__":
    main()
