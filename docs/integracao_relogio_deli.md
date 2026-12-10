# Guia Completo de Integração: Relógios de Ponto Biométricos Deli (Modelos E3765 e ES172)

Este documento reúne todas as abordagens técnicas, análises de modelos e arquitetura de código necessárias para comunicar uma aplicação própria com os terminais biométricos da marca **Deli**, com foco especial na integração utilizando a linguagem **Python**.

---

## 1. Visão Geral das Abordagens de Integração

A integração com os dispositivos Deli varia consoante o hardware e a conectividade do modelo escolhido. Existem três formas principais de estabelecer esta comunicação:

### A. SDK Oficial da Deli (Rede Local / TCP-IP)
A fabricante disponibiliza o pacote **DELI Offline SDK Protocol** no seu centro oficial de downloads. Este protocolo define a comunicação estruturada (em bytes/hexadecimal) através de ligações baseadas em sockets TCP/IP.
* **Indicado para:** Modelos avançados com interface de rede (Cabo ou Wi-Fi), como a linha ES172, ES173 e ES174.
* **Custo:** Totalmente gratuito (Sem custos de licenciamento).
* **Complexidade:** Alta (Exige programação de baixo nível para tratamento de sockets e conversão de bytes).

### B. Gateways de Biometria na Nuvem (API REST / Webhooks)
Utilização de plataformas intermédias de terceiros baseadas no modelo SaaS (Software as a Service), como o **Cams Biometrics Gateway**. O gateway atua como um tradutor: liga-se ao hardware proprietário e converte os dados numa API Web baseada em JSON sobre HTTPS.
* **Indicado para:** Projetos que exigem rapidez de desenvolvimento e independência da linguagem de programação.
* **Custo:** Pago (Modelo de subscrição mensal ou anual por dispositivo conectado).
* **Complexidade:** Baixa (Qualquer programador Web consegue integrar através de HTTP POST/Webhooks).

### C. Integração por Ficheiros (Offline / USB)
Abordagem estritamente offline aplicável a modelos básicos de ponto que não possuem qualquer interface de comunicação de rede.
* **Indicado para:** Modelos isolados (ex: Deli E3765, ES151, ES152).
* **Funcionamento:** O operador descarrega um ficheiro Excel/CSV via Pendrive e faz o upload manual no painel do seu software.

---

## 2. Análise Detalhada por Modelo

### Modelo: Deli E3765 (Terminal Offline)
* **Conectividade:** Apenas porta USB (Sem suporte a Cabo de Rede ou Wi-Fi).
* **Classificação:** Dispositivo "Single Use" (Isolado).
* **Estratégia de Integração:** O seu ecossistema Python deve disponibilizar uma rota de upload de ficheiros. O operador insere um pendrive formatado em **FAT32** no E3765, exporta o relatório de assiduidade através do menu do aparelho e submete o ficheiro (`.XLS` / `.CSV`) no seu sistema.
* **Exemplo Conceitual em Python (Flask + Pandas):**
  ```python
  import pandas as pd
  from flask import Flask, request, jsonify

  app = Flask(__name__)

  @app.route('/importar-ponto-deli', methods=['POST'])
  def importar_deli():
      if 'file' not in request.files:
          return jsonify({"erro": "Nenhum arquivo enviado"}), 400
      
      arquivo = request.files['file']
      dados = pd.read_excel(arquivo, sheet_name="Attendance Log") 
      
      for index, linha in dados.iterrows():
          user_id = linha['User ID']
          data_hora = linha['Time']
          # Processar e guardar na Base de Dados
      return jsonify({"status": "sucesso"})
  ```
* **Limitações:** Cadastro de utilizadores (limite de 200 faces / 1.000 digitais) e gestão de memória (máximo de 100.000 registos) têm de ser feitos **manualmente no teclado do aparelho**.

### Modelo: Deli ES172 (Terminal Avançado com Wi-Fi/Rede)
* **Conectividade:** Possui placa de rede física (LAN/RJ45) e módulo **Wi-Fi**.
* **Classificação:** Dispositivo compatível com SDK.
* **Estratégia de Integração:** O aparelho funciona como um cliente TCP que se liga a um servidor centralizado (a sua aplicação em Python) através da rede sem fios local.

---

## 3. Implementação do SDK em Python para o Deli ES172 (Wi-Fi)

Mesmo operando através de uma ligação Wi-Fi, a comunicação subjacente utiliza o protocolo **TCP/IP**. O script Python abaixo abre uma porta de rede, escuta as transmissões do relógio Deli ES172 em tempo real e envia a resposta de confirmação (ACK) necessária exigida pelo SDK.

### Pré-requisitos de Infraestrutura:
1. **IP Fixo no Servidor:** O computador que executa o script Python deve ter um IP estático na rede local (ex: `192.168.1.50`).
2. **Definições no Relógio:** No menu do Deli ES172, configure o IP do Servidor para o endereço do computador e defina a porta de comunicação (ex: `7005`).

### Código do Servidor de Sockets TCP (Multi-Thread):

```python
import socket
import threading

# Configurações do Servidor
HOST = '0.0.0.0'  # Escuta em todas as interfaces de rede locais
PORTA = 7005      # Deve coincidir com a configuração efetuada no relógio Deli

def processar_dados_deli(dados_brutos):
    """
    Tratamento e descompactação do array de bytes recebido.
    A estrutura posicional exata deve ser validada no manual 'DELI Offline SDK Protocol'.
    """
    if not dados_brutos:
        return None
    try:
        # Exemplo de leitura de texto simples enviado pelo protocolo
        mensagem = dados_brutos.decode('utf-8', errors='ignore').strip()
        
        # Em protocolos binários puros, utiliza-se a extração por posições/fatias:
        # user_id = int.from_bytes(dados_brutos[4:8], byteorder='little')
        
        return mensagem
    except Exception as e:
        print(f"Erro na descodificação: {e}")
        return None

def gerir_conexao_relogio(conexao, endereco):
    print(f"[CONEXÃO CHAVE] Relógio Deli conectado via Wi-Fi: {endereco}")
    try:
        while True:
            # Recebe o fluxo de bytes enviado pelo hardware
            dados_brutos = conexao.recv(1024)
            if not dados_brutos:
                break
                
            print(f"[RAW HEX] Bytes recebidos: {dados_brutos.hex().upper()}")
            
            log_ponto = processar_dados_deli(dados_brutos)
            if log_ponto:
                print(f"[PROCESSADO] Registro extraído: {log_ponto}")
                # Código para salvar na base de dados (Ex: SQL) vai aqui

            # --- ENVIO DE CONFIRMAÇÃO (ACK) ---
            # OBRIGATÓRIO: O SDK Deli exige uma resposta do servidor.
            # Caso contrário, o relógio tentará reenviar indefinidamente o mesmo ponto.
            bytes_confirmacao = b'\x06'  # Exemplo de byte ACK padrão
            conexao.sendall(bytes_confirmacao)
            
    except Exception as e:
        print(f"[ERRO SUITE] Falha na comunicação com o dispositivo: {e}")
    finally:
        conexao.close()
        print(f"[DESCONECTADO] Conexão terminada com {endereco}")

def iniciar_servidor():
    servidor = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    servidor.bind((HOST, PORTA))
    servidor.listen()
    print(f"[STATUS] Servidor Python ativo na porta {PORTA}. Aguardando o Deli ES172...")
    
    while True:
        conexao, endereco = servidor.accept()
        # Criação de thread dedicada para evitar bloqueios em oscilações de sinal Wi-Fi
        thread = threading.Thread(target=gerir_conexao_relogio, args=(conexao, endereco))
        thread.start()

if __name__ == "__main__":
    iniciar_servidor()
```

---

## 4. Recomendações e Boas Práticas

* **Arquitetura Assíncrona:** A utilização de `threading` ou `asyncio` em Python é mandatória devido à natureza volátil das conexões Wi-Fi, garantindo que quebras de sinal num ponto físico não congelem o restante barramento do sistema.
* **Mecanismo de ACK:** Certifique-se de validar o byte exato de confirmação no manual do SDK oficial. Se a sua aplicação aceitar a conexão mas não responder com o ACK esperado, a memória local do ES172 não será limpa e gerará duplicados nas transmissões seguintes.
* **Fallback USB:** Mantenha rotinas de leitura de arquivos em Excel/CSV estruturadas no seu software. Caso a rede sem fios do cliente sofra uma interrupção prolongada, o operador poderá utilizar o método offline via pendrive temporariamente.