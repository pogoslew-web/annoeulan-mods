#!/usr/bin/env python3
"""Fabrique games/jeux.json : une fiche par jeu. Le programme peut aussi lire d'autres fiches
au même format dans le dossier « jeux » à côté de lui."""
import json, os
D=[]
def s(key,label,type='text',default='',**k): return dict(key=key,label=label,type=type,default=default,**k)
def opts(*l): return [dict(v=str(a),label=b) for a,b in l]
NAME=lambda d,**k: s('name','Nom de la partie','text',d,max=60,**k)
PW=lambda **k: s('password','Mot de passe','password','',help='Vide : tout le monde peut entrer.',**k)
MAX=lambda d,m,**k: s('max','Joueurs maximum','int',d,min=2,max=m,**k)
MAP=lambda d,**k: s('map','Première carte','map',d,**k)
MAPS=lambda **k: s('maps','Cartes suivantes','maps',[],help='Dans l\'ordre choisi. Aucune : la même carte recommence.',**k)
CFG=s('cfg','Lignes de configuration en plus','area','',advanced=True,local=True,help='Ajoutées à la fin du fichier de configuration.')
def port(key,label,default,proto='udp',**k): return dict(key=key,label=label,default=default,proto=proto,**k)
def ded(name,app,own=''): return f'Le dossier ou le zip du serveur dédié « {name} Dedicated Server » (outil Steam numéro {app}{own}).'
def game(id,name,**k): D.append(dict(id=id,name=name,kind='dedicated',**k)); return D[-1]
def host(id,name,year,players,slug,note=''): D.append(dict(id=id,name=name,year=year,players=players,kind='host',about=note))
BSP=lambda g: dict(files=[g+'/maps/*.bsp'])

# ------------------------------------------------------------------ moteur Source
SRC_PLAYERS={'cmd':'status','re':r'^#\s+(?P<id>\d+)\s+(?:\d+\s+)?"(?P<name>.*)"\s+(?P<uid>\S+)','bot':'BOT'}
def source(id,name,folder,app,year,players,maps,dmap,extra=[],cfg='',args=[],mapre='',**k):
    st=[NAME('AnnoeuLan '+name,live='hostname "{{.v}}"'),MAP(dmap),MAPS(),MAX(min(players,32),k.pop('cap',64)),PW(live='sv_password "{{.v}}"')]+extra+[
        s('timelimit','Durée d\'une carte (minutes)','int',k.pop('time',30),min=0,max=240,help='0 : sans limite.',live='mp_timelimit {{.v}}'),
        s('alltalk','Tout le monde s\'entend au micro','bool',False,live='sv_alltalk {{if .v}}1{{else}}0{{end}}',advanced=True),
        s('fastdl','Débit maximum pour les joueurs','bool',True,advanced=True,help='Conseillé sur un réseau local.'),CFG]
    return game(id,name,year=year,players=players,exe=['srcds.exe','srcds_win64.exe'],marker=[folder+'/gameinfo.txt'],
      steam=dict(app=app),bind=True,
      ports=[port('port','Port du jeu',27015,'udp+tcp',lan=27020),port('clientport','Port interne',27105,'udp',advanced=True)],
      join='steam://connect/{addr}',joinText='Console du jeu : connect {addr}',
      query=dict(proto='a2s',port='port'),control=dict(type='rcon',port='port'),
      settings=st,maps=BSP(folder)|dict(exclude=k.pop('exclude','^(test_|background|credits|tr_)'),default=maps),
      console=True,logfile=folder+'/console.log',args=['-console','-condebug','-game',folder,'-nocrashdialog','-ip','{{.ip}}','-port','{{.port}}','-strictportbind','+clientport','{{.clientport}}']+args+['-maxplayers','{{.max}}','+maxplayers','{{.max}}','+sv_lan','1','+servercfgfile','annoeulan_{{.id}}.cfg','+map','{{.map}}'],
      files=[dict(path=folder+'/cfg/annoeulan_{{.id}}.cfg',text='''// Fait par le panneau Serveurs AnnoeuLan : modifié à chaque lancement
hostname "{{.name}}"
rcon_password "{{.secret}}"
sv_password "{{.password}}"
sv_lan 1
sv_cheats 0
mp_timelimit {{.timelimit}}
sv_alltalk {{if .alltalk}}1{{else}}0{{end}}
sv_logbans 0
sv_rcon_maxfailures 50
sv_rcon_minfailures 50
{{if .fastdl}}sv_minrate 100000
sv_maxrate 0
net_maxfilesize 64
{{end}}{{if .maps}}mapcyclefile "annoeulan_{{.id}}.txt"
{{end}}'''+cfg+'{{.cfg}}\n'),
        dict(path=folder+'/cfg/annoeulan_{{.id}}.txt',when='{{if .maps}}1{{end}}',text='{{range rotation .map .maps}}{{.}}\n{{end}}'),
        dict(path=folder+'/annoeulan_{{.id}}.txt',when='{{if .maps}}1{{end}}',text='{{range rotation .map .maps}}{{.}}\n{{end}}')],
      cmd=dict(stop='quit',map='changelevel {{.v}}',say='say {{.v}}',kick='kickid {{.v}}',players=SRC_PLAYERS),
      install=k.pop('install',ded(name,app)),**k)
BOTS=lambda pre,d=0: [s('bots','Compléter avec des bots jusqu\'à','int',d,min=0,max=32,help='0 : aucun bot. Un bot part quand un joueur arrive.',live=pre+'_quota {{.v}}')]
source('css','Counter-Strike: Source','cstrike',232330,2004,32,['de_dust2','de_dust','de_aztec','de_inferno','de_nuke','de_train','de_cbble','de_office','cs_office','cs_italy','cs_assault','cs_militia','cs_havana','de_chateau','de_piranesi','de_port','de_prodigy','de_tides','cs_compound'],'de_dust2',level='documented',
  extra=BOTS('bot')+[s('botlevel','Niveau des bots','select','1',options=opts((0,'Facile'),(1,'Normal'),(2,'Difficile'),(3,'Expert')),live='bot_difficulty {{.v}}'),
   s('ff','Tir allié','bool',False,live='mp_friendlyfire {{if .v}}1{{else}}0{{end}}'),
   s('freeze','Temps d\'achat au départ (secondes)','int',6,min=0,max=60,live='mp_freezetime {{.v}}'),
   s('roundtime','Durée d\'une manche (minutes)','int',3,min=1,max=9,live='mp_roundtime {{.v}}'),
   s('money','Argent de départ','int',800,min=800,max=16000,live='mp_startmoney {{.v}}')],
  cfg='bot_quota {{.bots}}\nbot_quota_mode fill\nbot_difficulty {{.botlevel}}\nbot_join_after_player 1\nmp_friendlyfire {{if .ff}}1{{else}}0{{end}}\nmp_freezetime {{.freeze}}\nmp_roundtime {{.roundtime}}\nmp_startmoney {{.money}}\n')
source('tf2','Team Fortress 2','tf',232250,2007,32,['ctf_2fort','cp_dustbowl','cp_badlands','cp_granary','cp_gravelpit','cp_well','pl_goldrush','pl_badwater','pl_upward','plr_pipeline','koth_harvest_final','koth_viaduct','koth_nucleus','koth_sawmill','ctf_turbine','ctf_sawmill','arena_lumberyard'],'ctf_2fort',level='documented',cap=32,
  extra=BOTS('tf_bot')+[s('botlevel','Niveau des bots','select','1',options=opts((0,'Facile'),(1,'Normal'),(2,'Difficile'),(3,'Expert')),live='tf_bot_difficulty {{.v}}',help='Les bots ne jouent que sur certaines cartes (koth, cp, pl, ctf).'),
   s('crits','Coups critiques au hasard','bool',True,live='tf_weapon_criticals {{if .v}}1{{else}}0{{end}}')],
  cfg='tf_bot_quota {{.bots}}\ntf_bot_quota_mode fill\ntf_bot_difficulty {{.botlevel}}\ntf_bot_join_after_player 1\ntf_weapon_criticals {{if .crits}}1{{else}}0{{end}}\n')
source('dods','Day of Defeat: Source','dod',232290,2005,32,['dod_anzio','dod_argentan','dod_avalanche','dod_colmar','dod_donner','dod_flash','dod_jagd','dod_kalt','dod_palermo'],'dod_anzio',level='documented',
  extra=[s('ff','Tir allié','bool',False,live='mp_friendlyfire {{if .v}}1{{else}}0{{end}}')],cfg='mp_friendlyfire {{if .ff}}1{{else}}0{{end}}\n')
source('gmod',"Garry's Mod",'garrysmod',4020,2006,32,['gm_construct','gm_flatgrass'],'gm_construct',level='documented',cap=128,time=0,
  extra=[s('mode','Mode de jeu','select','sandbox',options=opts(('sandbox','Bac à sable'),('terrortown','Trouble in Terrorist Town')),scan='garrysmod/gamemodes/*/',exclude='^base$')],
  args=['+gamemode','{{.mode}}'])
source('l4d2','Left 4 Dead 2','left4dead2',222860,2009,8,['c1m1_hotel','c2m1_highway','c3m1_plankcountry','c4m1_milltown_a','c5m1_waterfront','c6m1_riverbank','c7m1_docks','c8m1_apartment','c9m1_alleys','c10m1_caves','c11m1_greenhouse','c12m1_hilltop','c13m1_alpinecreek','c14m1_junkyard'],'c1m1_hotel',level='documented',cap=8,time=0,exclude='^(credits|curling|tutorial|background)',
  extra=[s('mode','Mode de jeu','select','coop',options=opts(('coop','Campagne'),('realism','Réalisme'),('versus','Versus'),('survival','Survie'),('scavenge','Récolte')),help='Campagne : 4 joueurs. Versus et Récolte : 8 joueurs.'),
   s('difficulty','Difficulté','select','Normal',options=opts(('Easy','Facile'),('Normal','Normal'),('Hard','Avancé'),('Impossible','Expert')),live='z_difficulty {{.v}}')],
  args=['+mp_gamemode','{{.mode}}'],cfg='z_difficulty {{.difficulty}}\nsv_allow_lobby_connect_only 0\nsv_gametypes "coop,realism,versus,survival,scavenge"\n')
source('reactivedrop','Alien Swarm: Reactive Drop','reactivedrop',582400,2017,8,['lobby'],'lobby',level='documented',cap=16,time=0,
  extra=[s('skill','Difficulté','select','2',options=opts((1,'Facile'),(2,'Normal'),(3,'Difficile'),(4,'Insensé'),(5,'Brutal')))],cfg='asw_skill {{.skill}}\n',notes=['Garde « lobby » comme première carte : les joueurs choisissent la mission dans le salon.'])
x=source('theship','The Ship: Murder Party','ship',2403,2006,32,['batavier','andrea','atalanta','cotopaxi','cyclops','eastland','huronian','krassin','raifuku'],'batavier',level='documented',
  install=ded('The Ship',2403,', il faut posséder le jeu'))

# ------------------------------------------------------------------ Quake III et Call of Duty
Q_PLAYERS={'cmd':'status','re':r'^\s*(?P<id>\d+)\s+(?P<score>-?\d+)\s+(?P<ping>\S+)\s+(?P<name>\S.*?)\s+\d+\s+(?P<uid>bot|loopback|localhost|\d+\.\d+\.\d+\.\d+(?::-?\d+)?)\s+-?\d+\s+\d+\s*$','bot':'bot'}
C_PLAYERS={'cmd':'status','re':r'^\s*(?P<id>\d+)\s+(?P<score>-?\d+)\s+(?P<ping>\S+)\s+(?P<guid>\S+)\s+(?P<name>\S.*?)\s+\d+\s+(?P<uid>\S+)\s+-?\d+\s+\d+\s*$'}
game('quake3','Quake III Arena',notes=['Vérifié avec OpenArena, qui a le même moteur.'],year=1999,players=16,level='tested',exe=['ioq3ded.exe','ioq3ded.x86_64.exe','ioq3ded.x86.exe','quake3e.ded.x64.exe','quake3e.ded.exe','ioquake3.x86_64.exe','ioquake3.x86.exe','ioquake3.exe','quake3.exe'],linux=['ioq3ded','q3ded'],marker=['baseq3/pak0.pk3'],
  install='Le dossier du jeu suffit (Quake III ou ioquake3).',ports=[port('port','Port du jeu',27960,lan=27963)],joinText='Console du jeu (²) : /connect {addr}',
  query=dict(proto='quake3',port='port'),control=dict(type='quake',port='port',gap=600),
  settings=[NAME('AnnoeuLan Quake III',live='sv_hostname "{{.v}}"'),s('mode','Mode de jeu','select','0',options=opts((0,'Chacun pour soi'),(1,'Duel'),(3,'Par équipes'),(4,'Capture du drapeau')),help='Capture du drapeau : cartes q3ctf.'),
    MAP('q3dm17'),MAPS(),MAX(16,64),PW(),s('bots','Compléter avec des bots jusqu\'à','int',0,min=0,max=16,live='bot_minplayers {{.v}}'),
    s('botlevel','Niveau des bots','select','3',options=opts((1,'Très facile'),(2,'Facile'),(3,'Normal'),(4,'Difficile'),(5,'Cauchemar')),live='g_spSkill {{.v}}'),
    s('fraglimit','Limite de points','int',30,min=0,max=500,live='fraglimit {{.v}}'),s('timelimit','Durée (minutes)','int',15,min=0,max=240,live='timelimit {{.v}}'),s('caplimit','Limite de drapeaux','int',8,min=0,max=100,live='capturelimit {{.v}}'),CFG],
  maps=dict(zip=dict(files='baseq3/*.pk3',inner='maps/*.bsp'),files=['baseq3/maps/*.bsp'],default=['q3dm17','q3dm6','q3dm7','q3dm13','q3tourney2','q3tourney4','q3ctf1','q3ctf2','q3ctf3','q3ctf4']),
  console=True,ascii=True,logfile='baseq3/qconsole.log',args=['+set','fs_basepath','{{.root}}','+set','fs_homepath','{{.root}}','+set','logfile','2','+set','dedicated','1','+set','net_port','{{.port}}','+set','com_hunkMegs','128','+set','sv_punkbuster','0','+exec','annoeulan_{{.id}}.cfg'],
  files=[dict(path='baseq3/annoeulan_{{.id}}.cfg',text='''seta sv_hostname "{{.name}}"
seta rconpassword "{{.secret}}"
seta g_password "{{.password}}"
seta g_needpass {{if .password}}1{{else}}0{{end}}
seta sv_maxclients {{.max}}
seta g_gametype {{.mode}}
seta fraglimit {{.fraglimit}}
seta timelimit {{.timelimit}}
seta capturelimit {{.caplimit}}
seta bot_enable 1
seta bot_minplayers {{.bots}}
seta g_spSkill {{.botlevel}}
seta sv_maxRate 0
seta sv_lanForceRate 1
{{.cfg}}
{{$all := rotation .map .maps}}{{$n := len $all}}{{range $i, $m := $all}}set ae{{$i}} "map {{$m}}; set nextmap vstr ae{{next $i $n}}"
{{end}}vstr ae0
''')],
  cmd=dict(stop='quit',map='map {{.v}}',say='say {{.v}}',kick='clientkick {{.v}}',players=Q_PLAYERS))
MODES_COD=opts(('war','Par équipes'),('dm','Chacun pour soi'),('sab','Sabotage'),('sd','Recherche et destruction'),('dom','Domination'),('koth','Quartier général'))
def cod(id,name,exe,marker,year,players,maps,dmap,modes,dmode,level,folder,scan,extra=[],pw='rcon_password',args=[],cfg='',**k):
  game(id,name,console=True,ascii=True,logfile=folder+'/console_mp.log' if id!='cod6' else '',year=year,players=players,level=level,exe=exe,marker=marker,ports=[port('port','Port du jeu',28960)],joinText='Console du jeu (²) : /connect {addr}',
   query=dict(proto='quake3',port='port'),control=dict(type='quake',port='port',gap=1100),
   settings=[NAME('AnnoeuLan '+name.replace('Call of Duty','CoD'),live='sv_hostname "{{.v}}"'),s('mode','Mode de jeu','select',dmode,options=modes),MAP(dmap),MAPS(),MAX(min(players,32),64),PW(live='g_password "{{.v}}"')]+extra+[CFG],
   maps=scan|dict(default=maps),
   args=args+['+set','dedicated','1','+set','net_port','{{.port}}','+set','sv_punkbuster','0','+set','sv_maxclients','{{.max}}','+exec','annoeulan_{{.id}}.cfg','+map_rotate'],
   files=[dict(path=folder+'/annoeulan_{{.id}}.cfg',text='''set sv_hostname "{{.name}}"
set '''+pw+''' "{{.secret}}"
set g_password "{{.password}}"
set g_gametype "{{.mode}}"
set logfile "2"
set sv_punkbuster "0"
set sv_pure "1"
set sv_maxPing "0"
set sv_maxRate "25000"
set sv_authorizemode "0"
'''+cfg+'''set sv_mapRotation "{{range rotation .map .maps}}gametype {{$.mode}} map {{.}} {{end}}"
set sv_mapRotationCurrent ""
{{.cfg}}
''')],cmd=dict(stop='quit',map='map {{.v}}',say='say {{.v}}',kick='clientkick {{.v}}',players=C_PLAYERS),**k)
cod('cod2','Call of Duty 2',['CoD2MP_s.exe'],['main/iw_00.iwd'],2005,32,['mp_toujane','mp_carentan','mp_burgundy','mp_dawnville','mp_leningrad','mp_matmata','mp_breakout','mp_brecourt','mp_decoy','mp_downtown','mp_farmhouse','mp_railyard','mp_trainstation','mp_rhine','mp_harbor'],'mp_toujane',
  opts(('tdm','Par équipes'),('dm','Chacun pour soi'),('sd','Recherche et destruction'),('ctf','Capture du drapeau'),('hq','Quartier général')),'tdm','documented','main',dict(zip=dict(files='main/*.iwd',inner='maps/mp/*.d3dbsp')),install='Le dossier du jeu suffit.')
cod('cod4','Call of Duty 4: Modern Warfare',['iw3mp.exe'],['main/iw_00.iwd'],2007,18,['mp_crash','mp_crossfire','mp_backlot','mp_strike','mp_vacant','mp_bog','mp_overgrown','mp_shipment','mp_pipeline','mp_countdown','mp_district','mp_bloc','mp_cargoship','mp_convoy','mp_farm','mp_citystreets','mp_showdown','mp_killhouse','mp_broadcast','mp_creek','mp_carentan'],'mp_crash',
  MODES_COD,'war','documented','main',dict(files=['zone/*/mp_*.ff','usermaps/mp_*/'],exclude='_load$'),
  extra=[s('hardcore','Mode réaliste','bool',False),s('killcam','Ralenti de la mort','bool',True),s('ff','Tir allié','bool',False),s('mod','Mod (dossier)','text','',advanced=True,pattern=r'^[A-Za-z0-9_\-]*$',help='Exemple : openwarfare, dans le dossier Mods.')],
  args=['{{if .mod}}+set{{end}}','{{if .mod}}fs_game{{end}}','{{if .mod}}mods/{{.mod}}{{end}}'],
  cfg='set scr_hardcore "{{if .hardcore}}1{{else}}0{{end}}"\nset scr_game_allowkillcam "{{if .killcam}}1{{else}}0{{end}}"\nset scr_team_fftype "{{if .ff}}1{{else}}0{{end}}"\n',install='Le dossier du jeu suffit (version 1.7 conseillée, la même sur tous les PC).')
cod('cod6','Call of Duty: Modern Warfare 2',['iw4x.exe'],['main/iw_00.iwd'],2009,18,['mp_afghan','mp_derail','mp_estate','mp_favela','mp_highrise','mp_invasion','mp_checkpoint','mp_quarry','mp_rundown','mp_rust','mp_boneyard','mp_nightshift','mp_subbase','mp_terminal','mp_underpass','mp_brecourt'],'mp_terminal',
  opts(('war','Par équipes'),('dm','Chacun pour soi'),('dom','Domination'),('sd','Recherche et destruction'),('sab','Sabotage'),('ctf','Capture du drapeau'),('koth','Quartier général')),'war','check','userraw',dict(files=['zone/*/mp_*.ff'],exclude='_load$'),args=['-dedicated'],cfg='set sv_lanOnly "1"\n',
  install='Le jeu d\'origine n\'a pas de serveur dédié : il faut le mod gratuit IW4x, sur tous les PC. Sinon un joueur héberge la partie.')
game('cod8','Call of Duty: Modern Warfare 3',console=True,ascii=True,year=2011,players=18,level='check',exe=['iw5mp_server.exe'],steam=dict(app=42750),ports=[port('port','Port du jeu',27016),port('queryport','Port d\'interrogation',27014),port('authport','Port Steam',8766,advanced=True),port('masterport','Port maître',27018,advanced=True)],
  query=dict(proto='a2s',port='queryport'),control=dict(type='quake',port='port',gap=1100),joinText='Dans le jeu : liste des serveurs, onglet LAN.',install=ded('MW3',42750),
  settings=[NAME('AnnoeuLan MW3'),s('mode','Mode de jeu','select','TDM_default',options=opts(('TDM_default','Par équipes'),('FFA_default','Chacun pour soi'),('DOM_default','Domination'),('SD_default','Recherche et destruction'),('KC_default','Élimination confirmée'),('CTF_default','Capture du drapeau'))),MAP('mp_dome'),MAPS(),MAX(18,18),PW(),CFG],
  maps=dict(default=['mp_dome','mp_alpha','mp_bootleg','mp_bravo','mp_carbon','mp_exchange','mp_hardhat','mp_interchange','mp_lambeth','mp_mogadishu','mp_paris','mp_plaza2','mp_radar','mp_seatown','mp_underground','mp_village']),
  args=['+set','dedicated','1','+set','sv_config','annoeulan_{{.id}}.cfg','+set','net_port','{{.port}}','+set','net_queryPort','{{.queryport}}','+set','net_authPort','{{.authport}}','+set','net_masterServerPort','{{.masterport}}','+set','sv_maprotation','annoeulan_{{.id}}','+start_map_rotate'],
  files=[dict(path='admin/annoeulan_{{.id}}.cfg',text='set sv_hostname "{{.name}}"\nset rcon_password "{{.secret}}"\nset g_password "{{.password}}"\nset sv_maxclients "{{.max}}"\nset sv_maprotation "annoeulan_{{.id}}"\n{{.cfg}}\n'),
         dict(path='admin/annoeulan_{{.id}}.dspl',text='{{range rotation .map .maps}}{{.}},{{$.mode}},1\n{{end}}')],
  cmd=dict(stop='quit',map='map {{.v}}',say='say {{.v}}',kick='clientkick {{.v}}',players=C_PLAYERS))

# ------------------------------------------------------------------ Battlefield
def bfcon(vn): return '''game.serverName "{{.name}}"
game.serverDedicated 1
game.serverGameTime {{.timelimit}}
game.serverMaxPlayers {{.max}}
game.serverScoreLimit 0
game.serverInternet 0
game.serverNumberOfRounds {{.rounds}}
game.serverSpawnTime {{.spawn}}
game.serverSpawnDelay 3
game.serverGameStartDelay 10
game.serverGameRoundStartDelay 10
game.serverSoldierFriendlyFire {{if .ff}}100{{else}}0{{end}}
game.serverVehicleFriendlyFire {{if .ff}}100{{else}}0{{end}}
game.serverSoldierFriendlyFireOnSplash {{if .ff}}100{{else}}0{{end}}
game.serverVehicleFriendlyFireOnSplash {{if .ff}}100{{else}}0{{end}}
game.serverTicketRatio {{.tickets}}
game.serverAlliedTeamRatio 1
game.serverAxisTeamRatio 1
game.serverCoopAiSkill 75
game.serverCoopCpu 20
game.serverPassword "{{.password}}"
game.serverReservedPassword ""
game.serverNumReservedSlots 0
game.serverBandwidthChokeLimit 0
game.serverMaxAllowedConnectionType CTLanT1
game.serverAllowNoseCam 1
game.serverFreeCamera 0
game.serverExternalViews 1
game.serverAutoBalanceTeams 1
game.serverNameTagDistance 100
game.serverNameTagDistanceScope 300
game.serverKickBack 0.000000
game.serverKickBackOnSplash 0.000000
game.serverIP 0.0.0.0
game.serverPort {{.port}}
game.gameSpyLANPort {{.queryport}}
game.gameSpyPort {{.queryport}}
game.ASEPort 14690
game.serverHitIndication 1
game.serverTKPunishMode 0
game.serverCrossHairCenterPoint 1
game.serverDeathCameraType 1
game.serverContentCheck 0
game.serverEventLogging 0
game.serverPunkBuster 0
{{.cfg}}
'''
BFSET=lambda n,t: [NAME(n)]+[MAPS(),MAX(32,64),PW(),s('tickets','Tickets (%)','int',t,min=10,max=1000),s('rounds','Manches par carte','int',2,min=1,max=20),s('timelimit','Durée (minutes)','int',0,min=0,max=240,help='0 : sans limite.'),s('spawn','Attente avant de revenir (secondes)','int',10,min=1,max=60),s('ff','Tir allié','bool',True),CFG]
def bfold(id,name,exe,mod,p,lvl,qp,year,maps,dmap):
  st=BFSET('AnnoeuLan '+name,100); st[1:1]=[s('mode','Mode de jeu','select','GPM_CQ',options=opts(('GPM_CQ','Conquête'),('GPM_CTF','Capture du drapeau'),('GPM_TDM','Par équipes'),('GPM_COOP','Coopération avec des bots'))),MAP(dmap)]
  game(id,name,console=True,ascii=True,year=year,players=64,level='documented',exe=exe,marker=[f'Mods/{mod}'],single=True,visible=True,ports=[port('port','Port du jeu',p),port('queryport','Port d\'interrogation',qp)],query=dict(proto=lvl,port='queryport'),
   joinText='Dans le jeu : Multijoueur > Réseau local.',install='Dossier du jeu avec le serveur dédié (fichier '+exe[0]+').',settings=st,maps=dict(files=[f'Mods/{mod}/Archives/{mod}/levels/*.rfa',f'Mods/{mod}/Archives/bf1942/levels/*.rfa'],exclude=r'_\d{3}$',default=maps),
   args=['+game',mod,'+statusMonitor','1'],
   files=[dict(path=f'Mods/{mod}/Settings/ServerSettings.con',backup=True,text=bfcon(id)),dict(path=f'Mods/{mod}/Settings/MapList.con',backup=True,text='{{range rotation .map .maps}}game.addLevel {{.}} {{$.mode}} '+mod+'\n{{end}}game.setCurrentLevel {{.map}} {{.mode}} '+mod+'\n')],
   notes=['La carte se change en redémarrant le serveur (le panneau s\'en occupe).'])
bfold('bf1942','Battlefield 1942',['BF1942_w32ded.exe'],'bf1942',14567,'gamespy1',23000,2002,['wake','el_alamein','berlin','battle_of_the_bulge','battle_of_britain','battleaxe','bocage','gazala','guadalcanal','iwo_jima','kharkov','kursk','market_garden','midway','omaha_beach','stalingrad','tobruk'],'wake')
bfold('bfv','Battlefield Vietnam',['BfVietnam_w32ded.exe'],'BfVietnam',15567,'gamespy2',23000,2004,['ho_chi_minh_trail','hue-1968','ia_drang','khe_sahn','lang_vei','landing_zone_albany','operation_flaming_dart','operation_game_warden','operation_hastings','operation_irving','quang_tri-1968','quang_tri-1972','reclaiming_hue','saigon-1968','siege_of_khe_sahn'],'ho_chi_minh_trail')
def bf2(id,name,exe,mod,p,year,modes,dmode,maps,dmap):
  st=BFSET('AnnoeuLan '+name,100); st=[x for x in st if x['key']!='spawn']; st[1:1]=[s('mode','Mode de jeu','select',dmode,options=modes),MAP(dmap),s('size','Taille des cartes','select','32',options=opts((16,'Petite (16)'),(32,'Moyenne (32)'),(64,'Grande (64)')))]
  game(id,name,console=True,ascii=True,year=year,players=64,level='check',exe=exe,marker=[f'mods/{mod}'],ports=[port('port','Port du jeu',p),port('queryport','Port d\'interrogation',29900)],query=dict(proto='gamespy3',port='queryport'),
   joinText='Dans le jeu : Multijoueur > adresse {addr}',install='Dossier du jeu avec le serveur dédié (fichier '+exe[0]+').',settings=st,maps=dict(files=[f'mods/{mod}/levels/*/'],default=maps),
   args=['+config',f'mods/{mod}/settings/annoeulan_{{{{.id}}}}.con','+mapList',f'mods/{mod}/settings/annoeulan_{{{{.id}}}}_cartes.con'],
   files=[dict(path=f'mods/{mod}/settings/annoeulan_{{{{.id}}}}.con',text='''sv.serverName "{{.name}}"
sv.password "{{.password}}"
sv.internet 0
sv.serverIP ""
sv.serverPort {{.port}}
sv.gameSpyPort {{.queryport}}
sv.maxPlayers {{.max}}
sv.numPlayersNeededToStart 1
sv.ticketRatio {{.tickets}}
sv.roundsPerMap {{.rounds}}
sv.timeLimit {{mul .timelimit 60}}
sv.scoreLimit 0
sv.startDelay 15
sv.endDelay 15
sv.spawnTime 15
sv.manDownTime 15
sv.soldierFriendlyFire {{if .ff}}100{{else}}0{{end}}
sv.vehicleFriendlyFire {{if .ff}}100{{else}}0{{end}}
sv.soldierSplashFriendlyFire {{if .ff}}100{{else}}0{{end}}
sv.vehicleSplashFriendlyFire {{if .ff}}100{{else}}0{{end}}
sv.autoBalanceTeam 1
sv.votingEnabled 1
sv.punkBuster 0
{{.cfg}}
'''),dict(path=f'mods/{mod}/settings/annoeulan_{{{{.id}}}}_cartes.con',text='{{range rotation .map .maps}}mapList.append "{{.}}" "{{$.mode}}" {{$.size}}\n{{end}}')],notes=['La carte se change en redémarrant le serveur (le panneau s\'en occupe).'])
bf2('bf2','Battlefield 2',['bf2_w32ded.exe'],'bf2',16567,2005,opts(('gpm_cq','Conquête'),('gpm_coop','Coopération avec des bots')),'gpm_cq',['strike_at_karkand','gulf_of_oman','mashtuur_city','sharqi_peninsula','kubra_dam','zatar_wetlands','dalian_plant','dragon_valley','daqing_oilfields','fushe_pass','songhua_stalemate','wake_island_2007'],'strike_at_karkand')
bf2('bf2142','Battlefield 2142',['BF2142_w32ded.exe'],'bf2142',17567,2006,opts(('gpm_cq','Conquête'),('gpm_ti','Titan'),('gpm_coop','Coopération avec des bots')),'gpm_cq',['belgrade','berlin','camp_gibraltar','cerbere_landing','fall_berlin','minsk','shuhia_taiba','sidi_power_plant','suez_canal','tunis_harbor','verdun'],'camp_gibraltar')

# ------------------------------------------------------------------ Unreal
def ucc(id,name,ini,year,players,p,modes,dmode,maps,dmap,glob,ext,extra,url,web,level='documented',**k):
  game(id,name,ascii=True,year=year,players=players,level=level,exe=['System/UCC.exe'],marker=['System/'+ini],cwd='System',visible=False,
   ports=[port('port','Port du jeu',p),port('queryport','Port d\'interrogation',p+1,offset='port+1'),port('webport','Administration web',web,'tcp',advanced=True)],query=dict(proto='unreal2',port='queryport'),
   settings=[NAME('AnnoeuLan '+name),s('mode','Mode de jeu','select',dmode,options=modes),MAP(dmap),MAX(min(players,16),32),PW()]+extra,maps=dict(files=[glob],default=maps,exclude='(?i)^(entry|kfintro|index|tut-|mov-|nointro)'),
   args=['server','{{.map}}'+ext+url+'?MaxPlayers={{.max}}?AdminName=admin?AdminPassword={{.secret}}{{if .password}}?GamePassword={{.password}}{{end}}','-port={{.port}}','-lanplay','ini=annoeulan_{{.id}}.ini','log=annoeulan_{{.id}}.log'],
   logfile='System/annoeulan_{{.id}}.log',
   files=[dict(path='System/annoeulan_{{.id}}.ini',mode='ini',source=['System/'+ini,'System/Default.ini'],text='''[URL]
Port={{.port}}
[Engine.GameReplicationInfo]
ServerName={{.name}}
ShortName={{.name}}
[IpDrv.MasterServerUplink]
DoUplink=False
UplinkToGamespy=False
[UWeb.WebServer]
bEnabled=True
ListenPort={{.webport}}
[Engine.AccessControl]
AdminPassword={{.secret}}
GamePassword={{.password}}
[Engine.GameInfo]
MaxPlayers={{.max}}
''')],links=[dict(label='Administration web du jeu (utilisateur : admin)',port='webport')],**k)
ucc('kf','Killing Floor','KillingFloor.ini',2009,6,7707,opts(('KFmod.KFGameType','Survie'),),'KFmod.KFGameType',['KF-WestLondon','KF-BioticsLab','KF-Farm','KF-Manor','KF-Offices','KF-FilthsCross','KF-Bedlam','KF-Crash','KF-Departed','KF-Foundry','KF-Hell','KF-Hospitalhorrors','KF-Icebreaker','KF-MountainPass','KF-Suburbia','KF-Waterworks','KF-Wyre'],'KF-WestLondon','Maps/KF-*.rom','.rom',
  [s('difficulty','Difficulté','select','2',options=opts((1,'Débutant'),(2,'Normal'),(4,'Difficile'),(5,'Suicidaire'),(7,'L\'enfer sur Terre'))),s('length','Longueur','select','1',options=opts((0,'Courte (4 vagues)'),(1,'Moyenne (7 vagues)'),(2,'Longue (10 vagues)')))],
  '?game={{.mode}}?VACSecured=false?Difficulty={{.difficulty}}?GameLength={{.length}}',8075,steam=dict(app=215350),joinText='Console du jeu : open {addr}',install=ded('Killing Floor',215350,', il faut posséder le jeu'))
ucc('ut2004','Unreal Tournament 2004','UT2004.ini',2004,32,7777,opts(('XGame.xDeathMatch','Chacun pour soi'),('XGame.xTeamGame','Par équipes'),('XGame.xCTFGame','Capture du drapeau'),('XGame.xBombingRun','Bombing Run'),('XGame.xDoubleDom','Double domination'),('Onslaught.ONSOnslaughtGame','Onslaught'),('UT2k4Assault.ASGameInfo','Assaut'),('SkaarjPack.Invasion','Invasion'),('BonusPack.xMutantGame','Mutant'),('BonusPack.xLastManStandingGame','Dernier survivant')),'XGame.xDeathMatch',['DM-Rankin','DM-Deck17','DM-Campgrounds2004','DM-Curse4','DM-Compressed','CTF-FaceClassic','CTF-Bridge-of-Fate','CTF-Grendelkeep','ONS-Torlan','ONS-Dawn','AS-Convoy','BR-Colossus','DOM-Core'],'DM-Rankin','Maps/*.ut2','',
  [s('bots','Compléter avec des bots jusqu\'à','int',0,min=0,max=32),s('goal','Limite de points','int',25,min=0,max=500),s('timelimit','Durée (minutes)','int',20,min=0,max=240)],
  '?game={{.mode}}?MinPlayers={{.bots}}?GoalScore={{.goal}}?TimeLimit={{.timelimit}}',8076,joinText='Console du jeu : open {addr}',install='Le dossier du jeu suffit.',notes=['Choisis une carte qui va avec le mode : DM, CTF, ONS (Onslaught), AS (Assaut), BR (Bombing Run), DOM.'])
game('swat4','SWAT 4',console=True,ascii=True,year=2005,players=16,level='documented',exe=['Content/System/Swat4DedicatedServer.exe'],marker=['Content/System/SwatGUIState.ini'],cwd='Content/System',single=True,ports=[port('port','Port du jeu',10480),port('queryport','Port d\'interrogation',10482,offset='port+2')],
  query=dict(proto='gamespy2',port='queryport'),joinText='Dans le jeu : Multijoueur > LAN.',install='Le dossier du jeu suffit. Lance une fois le jeu avant.',
  settings=[NAME('AnnoeuLan SWAT 4'),s('mode','Mode de jeu','select','MPM_BarricadedSuspects',options=opts(('MPM_BarricadedSuspects','Suspects retranchés'),('MPM_VIPEscort','Escorte de VIP'),('MPM_RapidDeployment','Déploiement rapide'),('MPM_COOP','Coopération'))),MAP('MP-ABomb'),MAPS(),MAX(16,16),PW(),s('rounds','Manches','int',5,min=1,max=50),s('roundtime','Durée d\'une manche (secondes)','int',900,min=60,max=7200)],
  maps=dict(files=['Content/Maps/MP-*.s4m','Content/Maps/SP-*.s4m'],default=['MP-ABomb','MP-Courthouse','MP-DNA','MP-FairfaxResidence','MP-Foodwall','MP-Hospital','MP-Hotel','MP-JewelryHeist','MP-MeatBarn','MP-PowerPlant','MP-RedLibrary','MP-Tenement','MP-TheHotel']),
  args=['-port={{.port}}'],logfile='Content/System/Swat4DedicatedServer.log',
  files=[dict(path='Content/System/SwatGUIState.ini',mode='ini',backup=True,clear=['Maps['],text='''[SwatGame.ServerSettings]
GameType={{.mode}}
ServerName={{.name}}
MaxPlayers={{.max}}
Password={{.password}}
bPassworded={{if .password}}True{{else}}False{{end}}
bLAN=True
bUseStatTracking=False
NumRounds={{.rounds}}
RoundTimeLimit={{.roundtime}}
AdminPassword={{.secret}}
{{$all := rotation .map .maps}}NumMaps={{len $all}}
{{range $i, $m := $all}}Maps[{{$i}}]={{$m}}
{{end}}''')])
game('chivalry','Chivalry: Medieval Warfare',console=True,ascii=True,year=2012,players=32,level='documented',steam=dict(app=220070),exe=['Binaries/Win64/UDK.exe','Binaries/Win32/UDK.exe'],cwd='exe',single=True,ports=[port('port','Port du jeu',7777),port('queryport','Port d\'interrogation',27015)],query=dict(proto='a2s',port='queryport'),
  joinText='Console du jeu : open {addr}',install=ded('Chivalry: Medieval Warfare',220070),settings=[NAME('AnnoeuLan Chivalry'),MAP('AOCTO-Moor_p'),MAX(32,64),PW()],maps=dict(files=['UDKGame/CookedPCServer/**/AOC*_p.udk','UDKGame/CookedPC*/**/AOC*_p.udk'],default=['AOCTO-Moor_p','AOCTO-Battlegrounds_v3_p','AOCTO-Citadel_p','AOCTO-DarkForest_p','AOCTO-Hillside_p','AOCTO-Stoneshill_p','AOCTO-Outpost_p','AOCFFA-Arena3_p','AOCFFA-Moor_p','AOCTD-Moor_p','AOCLTS-Arena3_p']),
  args=['{{.map}}?steamsockets?Port={{.port}}?QueryPort={{.queryport}}','-dedicated=true','-seekfreeloadingserver','-Port={{.port}}','-QueryPort={{.queryport}}'],
  files=[dict(path='UDKGame/Config/PCServer-UDKGame.ini',mode='ini',backup=True,text='[Engine.GameReplicationInfo]\nServerName={{.name}}\n[Engine.AccessControl]\nAdminPassword={{.secret}}\nGamePassword={{.password}}\n[Engine.GameInfo]\nMaxPlayers={{.max}}\n')])

# ------------------------------------------------------------------ Teeworlds
TW_PLAYERS={'cmd':'status','re':r"id=(?P<id>\d+) addr=\S+ (?:.* )?name='(?P<name>.*)' score=(?P<score>-?\d+)"}
def tw(id,name,marker,exe,modes,maps,dmap,extra,cfg,**k):
  game(id,name,year=2007,players=16,level='tested',exe=exe,linux=['teeworlds_srv'],marker=marker,ports=[port('port','Port du jeu',8303,lan=8310),port('econport','Console interne',8403,'tcp',advanced=True)],
   query=dict(proto='teeworlds',port='port'),control=dict(type='econ',port='econport'),joinText='Dans le jeu : Jouer > onglet LAN (Réseau local), la partie apparaît toute seule. Sinon : Favoris > ajouter {addr}',
   settings=[NAME(name,live='sv_name "{{.v}}"'),s('mode','Mode de jeu','select','dm',options=modes),MAP(dmap),MAPS(),MAX(16,64,live='sv_player_slots {{.v}}'),PW(live='password "{{.v}}"'),
     s('scorelimit','Score pour gagner','int',20,min=0,max=1000,live='sv_scorelimit {{.v}}',help='0 : sans limite. CTF : compte 200 points ou plus.'),s('timelimit','Durée (minutes)','int',0,min=0,max=1000,live='sv_timelimit {{.v}}'),s('warmup','Échauffement (secondes)','int',0,min=0,max=600),
     s('teamdamage','Tir allié','bool',False,live='sv_teamdamage {{if .v}}1{{else}}0{{end}}',help='Modes par équipes : les tirs touchent aussi les coéquipiers.')]+extra+[
     s('perip','Joueurs par adresse IP','int',4,min=1,max=64,advanced=True),CFG],
   maps=dict(files=['data/maps/*.map'],default=maps,preview='teeworlds'),args=['-f','annoeulan_{{.id}}.cfg'],
   files=[dict(path='annoeulan_{{.id}}.cfg',text='''sv_name "{{.name}}"
sv_port {{.port}}
sv_register 0
sv_gametype {{.mode}}
sv_map "{{.map}}"
sv_maprotation "{{if .maps}}{{range rotation .map .maps}}{{.}} {{end}}{{end}}"
password "{{.password}}"
sv_max_clients {{.max}}
sv_player_slots {{.max}}
sv_max_clients_per_ip {{.perip}}
sv_scorelimit {{.scorelimit}}
sv_timelimit {{.timelimit}}
sv_warmup {{.warmup}}
sv_teamdamage {{if .teamdamage}}1{{else}}0{{end}}
sv_rcon_password "{{.secret}}"
ec_port {{.econport}}
ec_password "{{.secret}}"
ec_bindaddr localhost
ec_output_level 1
'''+cfg+'{{.cfg}}\n')],cmd=dict(stop='shutdown',map='change_map {{.v}}',say='say {{.v}}',kick='kick {{.v}}',broadcast='broadcast {{.v}}',team='set_team {{.id}} {{.team}}',players=TW_PLAYERS),**k)
MO=[('dm','Chacun pour soi'),('tdm','Par équipes'),('ctf','Capture du drapeau'),('lms','Dernier survivant'),('lts','Dernière équipe')]
TM=['dm1','dm2','dm3','dm6','dm7','dm8','dm9','ctf1','ctf2','ctf3','ctf4','ctf5','ctf6','ctf7','ctf8','lms1']
tw('teeworldsae','Teeworlds AnnoeuLan',['data/ui/gametypes/zone.png'],['teeworlds_srv.exe'],opts(*(MO[:3]+[('zone','Garder la zone')]+MO[3:])),['Givrefolie','Cactorama','Lianapolis']+TM,'Givrefolie',
  [s('classes','Les six classes','bool',True),s('instant','Changer de classe tout de suite','bool',False,live='sv_ae_instant_class {{if .v}}1{{else}}0{{end}}'),s('bots','Compléter avec des bots jusqu\'à','int',0,min=0,max=16,live='sv_ae_bots {{.v}}'),s('botlevel','Niveau des bots','select','2',options=opts((1,'Facile'),(2,'Normal'),(3,'Difficile')),live='sv_ae_bot_level {{.v}}')],
  'sv_ae_classes {{if .classes}}1{{else}}0{{end}}\nsv_ae_instant_class {{if .instant}}1{{else}}0{{end}}\nsv_ae_bots {{.bots}}\nsv_ae_bot_level {{.botlevel}}\n',install='Le zip « Teeworlds AnnoeuLan » décompressé.',about='Le mod à six classes.')
next(g for g in D if g['id']=='teeworldsae')['cmd']['slay']='ae_kill {{.v}}'   # Edition 4 et plus : tue sans retirer de point
# le même jeu dans le navigateur (dossier teeworlds-web de Teeworlds-Web.zip, trouvé sur les disques, page ouverte par twweb.go) : le serveur n'écoute que sur ce PC
import copy
W=copy.deepcopy(next(g for g in D if g['id']=='teeworldsae'))
W.update(id='teeworldsweb',name='Teeworlds web',exe=['teeworlds_partie.exe'],linux=['teeworlds_partie'],marker=['page/index.html'],joinText='Rien à installer : ouvre cette adresse dans ton navigateur.',install='Décompresse « Teeworlds-Web.zip » n\'importe où sur ce PC : le panneau le trouve tout seul.',about='Le mod à six classes, joué dans une page web. Rien à installer chez les joueurs.')
W['ports'][0].update(label='Port du jeu et de la page',proto='udp+tcp',default=8304)   # toujours de 8304 à 8310
for x in W['settings']: x.update({'name':dict(default='Teeworlds'),'max':dict(max=16),'perip':dict(label='Joueurs par PC',max=16)}.get(x['key'],{}))
# le mode, les classes et les cartes changent pendant la partie : la carte est rechargée, les joueurs restent connectés
LIVE={'mode':dict(live='sv_gametype {{.v}}',reload=True),'classes':dict(live='sv_ae_classes {{if .v}}1{{else}}0{{end}}',reload=True,help='Sniper, Médecin, Ingénieur, Soutien, Chimiste, Assaut. Sans : le Teeworlds de base, avec ses armes à ramasser.'),
 'map':dict(live='sv_map "{{.v}}"'),'maps':dict(live='sv_maprotation "{{if .maps}}{{range rotation .map .maps}}{{.}} {{end}}{{end}}"'),'warmup':dict(live='sv_warmup {{.v}}'),'perip':dict(live='sv_max_clients_per_ip {{.v}}'),
 'instant':dict(help='Sinon, la nouvelle classe arrive à la prochaine vie.'),'bots':dict(help='0 : aucun bot.')}
for x in W['settings']: x.update(LIVE.get(x['key'],{}))
W['maps']['names']=dict(ctf1='Herbeval',ctf2='Glacefort',ctf3='Sablenuit',ctf4='Ravinelle',ctf5='Nuagîles',ctf6='Piranhia',ctf7='Prairivale',ctf8='Lunaliane',dm1='Verdurette',dm2='Taupinia',dm3='Frimabourg',dm6='Sablopuits',dm7='Luciolia',dm8='Crevaglace',dm9='Mygalia',lms1='Survival')   # les noms montrés dans le jeu (src/game/ae_maps.cpp)
W['cmd'].update(reload='reload',map='sv_map "{{.v}}"')   # change_map attend dix secondes sur l'écran de fin
W['files'][0]['text']=W['files'][0]['text'].replace('sv_register 0\n','sv_register 0\nbindaddr 127.0.0.1\n'); assert 'bindaddr' in W['files'][0]['text']
D.append(W)
tw('teeworlds','Teeworlds',['data/maps/dm1.map'],['teeworlds_srv.exe'],opts(*MO),TM,'dm1',[],'',install='Le dossier du jeu suffit.',reject=['data/ui/gametypes/zone.png'])
for g in D: # les Teeworlds en .exe ne sont plus proposés : la fiche ne sert qu'à reconnaître leurs zips
  if g['id'] in('teeworlds','teeworldsae'): g['retired']=True

# ------------------------------------------------------------------ autres
game('minecraft','Minecraft',year=2010,players=20,level='documented',java=True,exe=['server.jar','minecraft_server*.jar','paper*.jar','purpur*.jar','spigot*.jar','fabric-server*.jar','forge-*.jar'],cwd='exe',stdin=True,ports=[port('port','Port du jeu',25565,'tcp')],
  query=dict(proto='minecraft',port='port'),control=dict(type='stdin'),joinText='Dans le jeu : Multijoueur > Connexion directe > {addr}',install='Le fichier officiel server.jar dans un dossier à lui, et Java installé sur ce PC. La bonne version de server.jar est celle du jeu des joueurs.',single=True,startWait=300,stopWait=60,
  settings=[NAME('AnnoeuLan Minecraft'),s('eula','J\'accepte le contrat de Minecraft (EULA)','bool',False,required='Il faut accepter le contrat de Minecraft : https://aka.ms/MinecraftEULA'),
   s('mode','Mode de jeu','select','survival',options=opts(('survival','Survie'),('creative','Créatif'),('adventure','Aventure'),('spectator','Spectateur')),live='defaultgamemode {{.v}}'),s('difficulty','Difficulté','select','normal',options=opts(('peaceful','Paisible'),('easy','Facile'),('normal','Normal'),('hard','Difficile')),live='difficulty {{.v}}'),
   MAX(20,200),s('world','Nom du monde','text','monde',pattern='^[A-Za-z0-9_-]+$',help='Un autre nom crée un nouveau monde. L\'ancien reste.'),s('seed','Graine du monde','text',''),s('ram','Mémoire (Mo)','int',2048,min=512,max=32768),
   s('pvp','Combat entre joueurs','bool',True),s('flight','Autoriser le vol','bool',False,advanced=True),s('view','Distance de vue','int',10,min=3,max=32,advanced=True)],
  args=['-Xms512M','-Xmx{{.ram}}M','-Dfile.encoding=UTF-8','-Dlog4j2.formatMsgNoLookups=true','-jar','{{.exe}}','nogui'],
  files=[dict(path='eula.txt',at='exe',text='# Accepté dans le panneau Serveurs AnnoeuLan\neula={{if .eula}}true{{else}}false{{end}}\n'),dict(path='server.properties',at='exe',mode='properties',text='''motd={{.name}}
server-port={{.port}}
gamemode={{.mode}}
difficulty={{.difficulty}}
max-players={{.max}}
level-name={{.world}}
level-seed={{.seed}}
pvp={{.pvp}}
online-mode=false
enforce-secure-profile=false
allow-flight={{.flight}}
view-distance={{.view}}
''')],cmd=dict(stop='stop',say='say {{.v}}',kick='kick {{.v}}'))
game('tmnf','TrackMania Nations Forever',logfile='Logs/ConsoleLog.{{.pid}}.txt',year=2008,players=32,level='tested',exe=['TrackmaniaServer.exe'],linux=['TrackmaniaServer'],marker=['GameData/DedicatedTrackMania.TrackMania.gbx'],ports=[port('port','Port du jeu',2350,'udp+tcp'),port('p2pport','Port d\'échange',3450,'udp+tcp',advanced=True),port('rpcport','Console interne',5000,'tcp',advanced=True)],
  query=dict(proto='trackmania',port='rpcport'),control=dict(type='gbx',port='rpcport'),joinText='Dans le jeu : Réseau local, la partie apparaît toute seule.',install='Le serveur gratuit « TrackMania Forever Dedicated Server » (TrackmaniaServer.exe), décompressé.',
  settings=[NAME('AnnoeuLan TrackMania',live='SetServerName "{{.v}}"'),s('mode','Mode de jeu','select','1',options=opts((1,'Contre la montre'),(0,'Manches'),(2,'Par équipes'),(3,'Tours'),(5,'Coupe'))),s('map','Série de circuits','map','Nations/NationsWhite'),MAX(32,200,live='SetMaxPlayers {{.v}}'),PW(live='SetServerPassword "{{.v}}"'),
   s('timelimit','Temps par circuit (minutes)','int',5,min=1,max=60),s('points','Points pour gagner (manches)','int',30,min=1,max=500)],
  maps=dict(tree='GameData/Tracks/MatchSettings',ext='.txt',exclude='^annoeulan',default=['Nations/NationsWhite','Nations/NationsGreen','Nations/NationsBlue','Nations/NationsRed'],label='Série'),
  args=['/lan','/nodaemon','/dedicated_cfg=annoeulan_{{.id}}.txt','/game_settings=MatchSettings/annoeulan_{{.id}}.txt'],
  files=[dict(path='GameData/Config/annoeulan_{{.id}}.txt',mode='xml',source=['GameData/Config/dedicated_cfg.txt'],text='''dedicated/authorization_levels/level[1]/password={{.secret}}
dedicated/authorization_levels/level[2]/password={{.secret}}
dedicated/authorization_levels/level[3]/password={{.secret}}
dedicated/server_options/name={{.name}}
dedicated/server_options/max_players={{.max}}
dedicated/server_options/password={{.password}}
dedicated/system_config/server_port={{.port}}
dedicated/system_config/server_p2p_port={{.p2pport}}
dedicated/system_config/xmlrpc_port={{.rpcport}}
dedicated/system_config/xmlrpc_allowremote=False
'''),dict(path='GameData/Tracks/MatchSettings/annoeulan_{{.id}}.txt',mode='xml',source=['GameData/Tracks/MatchSettings/{{.map}}.txt'],text='''playlist/gameinfos/game_mode={{.mode}}
playlist/gameinfos/timeattack_limit={{mul .timelimit 60000}}
playlist/gameinfos/rounds_pointslimit={{.points}}
playlist/gameinfos/team_pointslimit={{.points}}
playlist/gameinfos/cup_pointslimit={{.points}}
''')],cmd=dict(stop='StopServer',say='ChatSendServerMessage "{{.v}}"',kick='Kick "{{.v}}"',next='NextChallenge'),stopWait=6,actions=[dict(label='Circuit suivant',cmd='NextChallenge'),dict(label='Recommencer le circuit',cmd='ChallengeRestart')])
game('stk','SuperTuxKart',ascii=True,year=2025,players=8,level='tested',exe=['supertuxkart.exe','build-x86_64/bin/supertuxkart.exe'],linux=['supertuxkart'],marker=['data/stk_config.xml'],stdin=True,ports=[port('port','Port du jeu',2759),port('queryport','Port de découverte',2757,fixed=True)],single=True,
  query=dict(proto='stk',port='queryport'),control=dict(type='stdin'),joinText='Dans le jeu : En ligne > Réseau local > Trouver un serveur.',install='Le dossier du jeu suffit.',
  settings=[NAME('AnnoeuLan SuperTuxKart'),s('mode','Mode de jeu','select','3',options=opts((3,'Course'),(4,'Contre la montre'),(6,'Football'),(7,'Mêlée générale'),(8,'Capture du drapeau'))),s('difficulty','Difficulté','select','1',options=opts((0,'Débutant'),(1,'Intermédiaire'),(2,'Expert'),(3,'SuperTux'))),MAX(8,24),PW(),
   s('owner','Le premier joueur arrivé lance la course','bool',True,help='Éteint : la course démarre toute seule.')],
  args=['--server-config={{.dir}}/annoeulan_{{.id}}.xml','--lan-server={{.name}}','--port={{.port}}','--network-console'],
  files=[dict(path='annoeulan_{{.id}}.xml',at='data',text='''<?xml version="1.0"?>
<server-config version="6">
  <server-name value="{{xml .name}}"/>
  <server-port value="{{.port}}"/>
  <server-mode value="{{.mode}}"/>
  <server-difficulty value="{{.difficulty}}"/>
  <wan-server value="false"/>
  <server-max-players value="{{.max}}"/>
  <private-server-password value="{{xml .password}}"/>
  <owner-less value="{{if .owner}}false{{else}}true{{end}}"/>
  <start-game-counter value="30"/>
  <official-karts-threshold value="0"/>
  <official-tracks-threshold value="0"/>
  <firewalled-server value="false"/>
</server-config>
''')],cmd=dict(stop='quit'))
game('blobby','Blobby Volley 2',ascii=True,year=2006,players=4,level='tested',exe=['blobby-server.exe'],linux=['blobby-server'],ports=[port('port','Port du jeu',1234)],cwd='exe',stdin=True,joinText='Dans le jeu : Jouer en ligne > adresse {ip}, port {port}',install='Le dossier du jeu suffit (blobby-server.exe).',control=dict(type='stdin'),
  settings=[NAME('AnnoeuLan Blobby Volley'),MAX(20,100)],args=['-n','-p','-c','annoeulan_{{.id}}.xml'],
  files=[dict(path='data/annoeulan_{{.id}}.xml',at='exe',text='''<?xml version="1.0" encoding="utf-8"?>
<userconfig>
	<var name="speeds" value="30 60 75 90 120"/>
	<var name="port" value="{{.port}}"/>
	<var name="maximum_clients" value="{{.max}}"/>
	<var name="name" value="{{xml .name}}"/>
	<var name="description" value="Partie de la LAN AnnoeuLan"/>
	<var name="rules" value="default.lua classic.lua back_defence.lua one_hit_wonder.lua the_double.lua blitz.lua firewall.lua sticky_mode.lua jumping_jack.lua tennis.lua"/>
</userconfig>
''')],cmd=dict(stop='exit'),notes=['Ce jeu ne donne ni le nombre ni la liste des joueurs.'])
game('haloce','Halo: Combat Evolved',console=True,ascii=True,year=2003,players=16,level='documented',exe=['haloded.exe','haloceded.exe'],ports=[port('port','Port du jeu',2302)],cwd='exe',query=dict(proto='gamespy2',port='port'),joinText='Dans le jeu : Multijoueur > Connexion directe > {addr}',install='Le serveur dédié gratuit de Halo PC ou Halo Custom Edition (haloded.exe ou haloceded.exe).',
  settings=[NAME('AnnoeuLan Halo'),s('mode','Mode de jeu','select','slayer',options=opts(('slayer','Chacun pour soi'),('team_slayer','Par équipes'),('ctf','Capture du drapeau'),('king','Roi de la colline'),('oddball','Oddball'),('race','Course'))),MAP('bloodgulch'),MAPS(),MAX(16,16),PW(),s('fraglimit','Score pour gagner','int',0,min=0,max=500,help='0 : valeur du mode.'),s('timelimit','Durée (minutes)','int',0,min=0,max=240),CFG],
  maps=dict(files=['maps/*.map'],exclude='^(bitmaps|sounds|loc|ui|a10|a30|a50|b30|b40|c10|c20|c40|d20|d40)$',default=['bloodgulch','beavercreek','boardingaction','carousel','chillout','damnation','dangercanyon','deathisland','gephyrophobia','hangemhigh','icefields','infinity','longest','prisoner','putput','ratrace','sidewinder','timberland','wizard']),
  args=['-path','.','-exec','annoeulan_{{.id}}.txt','-port','{{.port}}'],files=[dict(path='annoeulan_{{.id}}.txt',at='exe',text='''sv_name "{{.name}}"
sv_public 0
sv_maxplayers {{.max}}
sv_password "{{.password}}"
sv_rcon_password "{{short .secret}}"
{{if .fraglimit}}sv_scorelimit {{.fraglimit}}
{{end}}{{if .timelimit}}sv_timelimit {{.timelimit}}
{{end}}{{.cfg}}
{{range rotation .map .maps}}sv_mapcycle_add {{.}} {{$.mode}}
{{end}}sv_mapcycle_begin
''')])
game('halo2','Halo 2',console=True,ascii=True,year=2007,players=16,level='check',exe=['h2server.exe'],cwd='exe',visible=True,single=True,ports=[port('port','Port du jeu',2303)],joinText='Dans le jeu : Réseau local.',install='Le serveur dédié de Halo 2 pour Windows Vista (h2server.exe).',
  settings=[NAME('AnnoeuLan Halo 2'),s('launch','Type de serveur','select','-lan',options=opts(('-lan','Réseau local'),('-live','LIVE (ou Project Cartographer)')))],args=['{{.launch}}'],notes=['Le nom et les cartes se règlent dans la fenêtre du serveur Halo 2 (commandes « set » et « playlist »).'])
game('crysis','Crysis',console=True,ascii=True,year=2007,players=32,level='check',exe=['Bin32/CrysisDedicatedServer.exe','Bin64/CrysisDedicatedServer.exe'],ports=[port('port','Port du jeu',64087)],query=dict(proto='gamespy3',port='port'),joinText='Console du jeu : connect {ip} {port}',install='Le dossier du jeu suffit (Bin32/CrysisDedicatedServer.exe).',
  settings=[NAME('AnnoeuLan Crysis'),s('mode','Mode de jeu','select','InstantAction',options=opts(('InstantAction','Action instantanée'),('PowerStruggle','Lutte de pouvoir'))),MAP('multiplayer/ia/steelmill'),MAX(16,32),PW(),s('timelimit','Durée (minutes)','int',20,min=0,max=240),CFG],
  maps=dict(files=['Game/Levels/Multiplayer/IA/*/','Game/Levels/Multiplayer/PS/*/'],keep='Multiplayer',default=['multiplayer/ia/steelmill','multiplayer/ia/armada','multiplayer/ia/outpost','multiplayer/ia/quarry','multiplayer/ia/savanna','multiplayer/ps/beach','multiplayer/ps/mesa','multiplayer/ps/plantation','multiplayer/ps/refinery','multiplayer/ps/shore']),
  args=['+exec','annoeulan_{{.id}}.cfg'],files=[dict(path='annoeulan_{{.id}}.cfg',text='sv_servername = {{.name}}\nsv_port = {{.port}}\nsv_maxplayers = {{.max}}\nsv_password = {{.password}}\nsv_lanonly = 1\nsv_ranked = 0\nsv_gamerules = {{.mode}}\ng_timelimit = {{.timelimit}}\n{{.cfg}}\nmap {{.map}}\n')])
game('farcry2','Far Cry 2',console=True,ascii=True,year=2008,players=16,level='check',exe=['bin/FC2ServerLauncher.exe','FC2ServerLauncher.exe'],cwd='exe',visible=True,single=True,ports=[port('port','Port du jeu',9000),port('queryport','Port d\'interrogation',14001)],query=dict(proto='ase',port='queryport'),joinText='Dans le jeu : Multijoueur > LAN.',install='Le serveur dédié gratuit de Far Cry 2 (FC2ServerLauncher.exe).',
  settings=[s('config','Fichier de réglages (créé avec la fenêtre de Far Cry 2)','text','',local=True,help='Exemple : D:\\Jeux\\fc2.xml. Vide : la fenêtre de Far Cry 2 s\'ouvre pour tout régler.')],args=['{{if .config}}-start={{.config}}{{end}}'])
game('samhd','Serious Sam HD: The Second Encounter',console=True,ascii=True,year=2010,players=16,level='check',steam=dict(app=41080),exe=['Bin/SamHD_TSE_DedicatedServer.exe','Bin/SamHD_DedicatedServer.exe','Bin/DedicatedServer.exe'],cwd='',ports=[port('port','Port du jeu',27015),port('queryport','Port d\'interrogation',27016,offset='port+1')],query=dict(proto='a2s',port='queryport'),joinText='Dans le jeu : Multijoueur > Réseau local.',install=ded('Serious Sam HD: The Second Encounter',41080),
  settings=[NAME('AnnoeuLan Serious Sam'),MAX(16,16),s('extra','Options de lancement en plus','text','',local=True,advanced=True,help='Voir Help/DedicatedServer_Readme.txt dans le dossier du serveur.')],args=['+port','{{.port}}','+maxplayers','{{.max}}','+sessionname','{{.name}}','{{.extra}}'])
game('swbf2','Star Wars: Battlefront II',console=True,ascii=True,year=2005,players=32,level='check',exe=['GameData/BattlefrontII.exe','BattlefrontII.exe'],cwd='exe',single=True,ports=[port('port','Port du jeu',3658)],joinText='Dans le jeu : Multijoueur > LAN.',install='Le dossier du jeu suffit.',
  settings=[NAME('AnnoeuLan Battlefront II'),MAP('cor1c_con'),MAPS(),MAX(32,64),PW(),s('bots','Soldats contrôlés par l\'ordinateur','int',16,min=0,max=64),s('tickets','Renforts par équipe','int',200,min=10,max=999),s('difficulty','Difficulté des soldats','select','2',options=opts((1,'Facile'),(2,'Normal'),(3,'Difficile')))],
  maps=dict(default=[a+b for a in ['cor1','dag1','dea1','end1','fel1','geo1','hot1','kam1','kas2','mus1','myg1','nab2','pol1','tan1','uta1','yav1'] for b in (['c_con','g_con'] if a not in('hot1','end1') else ['g_con'])]),
  args=['/win','/norender','/nosound','/nointro','/autonet','dedicated','/resolution','640','480','/lan','/gamename','{{.name}}','{{if .password}}/password{{end}}','{{.password}}','/playerlimit','{{.max}}','/bots','{{.bots}}','/difficulty','{{.difficulty}}','{{range rotation .map .maps}}{{.}}\n{{$.tickets}}\n{{$.tickets}}\n{{end}}'],
  notes=['c : guerre des clones, g : guerre civile. Exemple : hot1g_con = Hoth.'])
game('vegas2',"Tom Clancy's Rainbow Six: Vegas 2",console=True,year=2008,players=16,level='check',exe=['Binaries/R6VegasServerLaunch.bat'],cwd='exe',visible=True,single=True,ports=[port('port','Port du jeu',45000,advanced=True)],joinText='Dans le jeu : Multijoueur > LAN.',install='Le dossier du jeu suffit (Binaries/R6VegasServerLaunch.bat).',settings=[],args=[],notes=['Les réglages se font dans Binaries/R6VegasServerLaunch.bat.'])

for a in [('aoe2','Age of Empires II',1999,8),('aoe3','Age of Empires III',2005,8),('aom','Age of Mythology: Extended Edition',2002,8),('amongus','Among Us',2018,15),('armymen','Army Men RTS',2002,4),('blur','Blur',2010,20),('cod7','Call of Duty: Black Ops',2010,18),('flatout2','FlatOut 2',2006,8),('gta3','Grand Theft Auto III',2001,1),('gta4','Grand Theft Auto IV',2008,16),('nfsmw','Need for Speed: Most Wanted',2005,8),('grid','Race Driver: GRID',2008,12),('revolt','Re-Volt',1999,12),('ron','Rise of Nations: Extended Edition',2003,8),('sgw','Sniper: Ghost Warrior',2010,12),('swracer','Star Wars Episode I: Racer',1999,8),('dow','Warhammer 40,000: Dawn of War',2004,8),('worms','Worms Armageddon',1999,8)]:
    host(*a,'')
# OpenArena : le jeu libre qui a le moteur de Quake III
import copy
Q=next(d for d in D if d['id']=='quake3'); O=json.loads(json.dumps(Q,ensure_ascii=False).replace('baseq3','baseoa').replace('AnnoeuLan Quake III','AnnoeuLan OpenArena').replace('q3dm17','oa_dm1'))
O.update(id='openarena',name='OpenArena',year=2005,players=16,exe=['oa_ded.exe'],linux=['oa_ded.x86_64'],marker=['baseoa/pak0.pk3'],about='Le jeu libre et gratuit qui ressemble à Quake III : même moteur, mêmes armes.',install='Le dossier ou le zip du jeu suffit.')
O.pop('notes',None); O['maps']['default']=['oa_dm1','oa_dm2','oa_dm3','oa_dm4','oa_dm5','oa_ctf1','oa_ctf2']
for x in O['settings']:
    if x['key']=='mode': x['help']='Capture du drapeau : cartes qui ont « ctf » dans leur nom.'
D.insert(D.index(Q)+1,O)

# ------------------------------------------------------------------ aide pour les joueurs qui téléchargent le zip
for i,x in dict(stk='run_game.bat',blobby='blobby.exe',openarena='openarena.exe').items():
    next(d for d in D if d['id']==i)['how']=f'Décompresse, puis lance {x}.'

# ------------------------------------------------------------------ sans internet : yes, steam (à préparer), maybe (à essayer), no
NET=dict(yes='teeworldsae teeworldsweb teeworlds stk blobby openarena tmnf quake3 cod2 cod4 bf1942 bfv bf2 ut2004 crysis haloce aoe2 aoe3 flatout2 nfsmw grid ron worms swat4 swbf2 amongus minecraft',
  steam='kf css tf2 dods gmod l4d2 reactivedrop theship',
  maybe='bf2142 farcry2 halo2 samhd vegas2 chivalry armymen blur cod7 gta4 revolt sgw swracer dow',no='cod6 cod8 aom gta3')
NOTE=dict(aom='Le multijoueur de cette réédition passe par Steam : il faut internet.',gta3='Ce jeu n\'a pas de mode multijoueur.',cod6='Le multijoueur d\'origine passe par les services de Steam : il faut internet.',cod8='Le multijoueur d\'origine passe par les services de Steam : il faut internet.',
  minecraft='Le serveur ne vérifie pas les comptes sur internet. Chaque joueur lance le jeu une fois avec internet avant la LAN.',amongus='Mode Local, sur le même réseau.')
for k,v in NET.items():
    for i in v.split(): next(d for d in D if d['id']==i)['net']=k
for k,v in NOTE.items(): next(d for d in D if d['id']==k)['netNote']=v
assert all('net' in d for d in D),[d['id'] for d in D if 'net' not in d]
# ------------------------------------------------------------------ aide de la console : commandes utiles, par famille de jeux
def H(g,c,a,d): return dict(g=g,c=c,a=a,d=d)
TW_HELP=[H('Infos','status','','Liste les joueurs : numéro, nom, score.'),
 H('Partie','change_map','<carte>','Change de carte tout de suite.'),H('Partie','restart','[secondes]','Recommence la manche (après un compte à rebours).'),H('Partie','pause','','Met la partie en pause, ou la reprend.'),
 H('Messages','say','<texte>','Message dans le chat de la partie.'),H('Messages','broadcast','<texte>','Message en grand au milieu de l\'écran.'),
 H('Joueurs','kick','<numéro> [raison]','Sort un joueur (numéro donné par status).'),H('Joueurs','ban','<numéro> [minutes] [raison]','Bannit un joueur pour la durée choisie.'),H('Joueurs','unban','<adresse>','Lève un bannissement.'),H('Joueurs','bans','','Liste les bannissements.'),
 H('Équipes','set_team','<numéro> <équipe>','Change l\'équipe d\'un joueur : -1 spectateur, 0 rouge, 1 bleu.'),H('Équipes','set_team_all','<équipe>','Met tout le monde dans la même équipe.'),H('Équipes','swap_teams','','Échange les deux équipes.'),H('Équipes','shuffle_teams','','Mélange les équipes.'),H('Équipes','lock_teams','','Bloque ou débloque les changements d\'équipe.'),
 H('Règles','sv_scorelimit','<nombre>','Score pour gagner (0 : sans limite).'),H('Règles','sv_timelimit','<minutes>','Durée de la manche (0 : sans limite).'),H('Règles','sv_player_slots','<nombre>','Places pour jouer (les autres regardent).'),H('Règles','password','"<texte>"','Mot de passe de la partie ("" pour l\'enlever).')]
Q3_HELP=[H('Infos','status','','Liste les joueurs : numéro, nom, ping.'),H('Infos','cmdlist','','Toutes les commandes du serveur.'),
 H('Partie','map','<carte>','Charge une carte.'),H('Partie','map_restart','','Recommence la carte en cours.'),
 H('Messages','say','<texte>','Message à tous les joueurs.'),
 H('Joueurs','clientkick','<numéro>','Sort un joueur (numéro donné par status).'),H('Joueurs','kick','<nom>','Sort un joueur par son nom.'),H('Joueurs','addbot','<nom> [niveau 1 à 5]','Ajoute un bot (ex. addbot sarge 3).'),H('Joueurs','kick allbots','','Retire tous les bots.'),
 H('Règles','fraglimit','<nombre>','Nombre de frags pour gagner.'),H('Règles','timelimit','<minutes>','Durée de la carte.'),H('Règles','capturelimit','<nombre>','Drapeaux pour gagner (capture du drapeau).'),H('Règles','g_gametype','<mode>','Mode : 0 chacun pour soi, 1 duel, 3 équipes, 4 drapeau ; puis map_restart.')]
COD_HELP=[H('Infos','status','','Liste les joueurs : numéro, nom, ping.'),
 H('Partie','map','<carte>','Charge une carte (ex. map mp_carentan).'),H('Partie','map_rotate','','Passe à la carte suivante de la liste.'),H('Partie','map_restart','','Recommence la carte en cours.'),H('Partie','fast_restart','','Recommence la manche sans recharger.'),
 H('Messages','say','<texte>','Message à tous les joueurs.'),
 H('Joueurs','clientkick','<numéro>','Sort un joueur (numéro donné par status).'),H('Joueurs','kick','<nom>','Sort un joueur par son nom.'),
 H('Règles','g_gametype','<mode>','Mode de jeu (ex. dm, tdm, sd), puis map_restart.')]
SRC_HELP=[H('Infos','status','','Liste les joueurs : numéro, nom, ping.'),H('Infos','find','<mot>','Cherche les réglages qui contiennent ce mot.'),
 H('Partie','changelevel','<carte>','Change de carte (ex. changelevel de_dust2).'),H('Partie','mp_restartgame','<secondes>','Recommence la partie après ce délai.'),
 H('Messages','say','<texte>','Message à tous les joueurs.'),
 H('Joueurs','kick','<nom>','Sort un joueur par son nom.'),H('Joueurs','kickid','<numéro>','Sort un joueur (numéro donné par status).'),
 H('Règles','mp_timelimit','<minutes>','Durée de la carte.'),H('Règles','mp_friendlyfire','<0 ou 1>','Tirs sur les coéquipiers.')]
CSS_HELP=[H('Joueurs','bot_add','','Ajoute un bot.'),H('Joueurs','bot_kick','','Retire tous les bots.'),H('Règles','mp_maxrounds','<nombre>','Nombre de manches avant de changer de carte.')]
MC_HELP=[H('Infos','list','','Liste les joueurs connectés.'),H('Infos','help','','Toutes les commandes du serveur.'),
 H('Messages','say','<texte>','Message à tous les joueurs.'),
 H('Joueurs','kick','<joueur>','Sort un joueur.'),H('Joueurs','ban','<joueur>','Bannit un joueur.'),H('Joueurs','pardon','<joueur>','Lève un bannissement.'),H('Joueurs','op','<joueur>','Donne les droits d\'organisateur dans le jeu.'),H('Joueurs','deop','<joueur>','Retire ces droits.'),H('Joueurs','tp','<joueur> <autre joueur>','Téléporte un joueur vers un autre.'),
 H('Monde','time set','<day|night>','Met le jour ou la nuit.'),H('Monde','weather','<clear|rain>','Change la météo.'),H('Monde','gamemode','<survival|creative> <joueur>','Change le mode d\'un joueur.'),H('Monde','difficulty','<peaceful|easy|normal|hard>','Change la difficulté.'),H('Monde','save-all','','Enregistre le monde tout de suite.')]
for d in D:
  i=d['id']
  if i.startswith('teeworlds'): d['cmdHelp']=TW_HELP+([H('Joueurs','ae_kill','<numéro>','Tue un joueur : il réapparaît aussitôt, sans perdre de point.')] if i in('teeworldsae','teeworldsweb') else [])
  elif i in('quake3','openarena'): d['cmdHelp']=Q3_HELP
  elif i in('cod2','cod4','cod6'): d['cmdHelp']=COD_HELP
  elif (d.get('control') or {}).get('type')=='rcon': d['cmdHelp']=SRC_HELP+(CSS_HELP if i=='css' else [])
  elif i=='minecraft': d['cmdHelp']=MC_HELP

json.dump(D,open(os.path.join(os.path.dirname(os.path.abspath(__file__)),'jeux.json'),'w'),ensure_ascii=False,indent=1)
print(len(D),'jeux,',sum(d['kind']=='dedicated' for d in D),'avec serveur dédié')
