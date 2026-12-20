// Fixture: a short excerpt in the format of the game's
// code/modules/collectibles/stickers.dm, for running the site locally.

#define STICKER_COMMON    1
#define STICKER_UNCOMMON  2
#define STICKER_RARE      3
#define STICKER_LEGENDARY 4

#define STICKER_AGE_STONE      "Stone Age"
#define STICKER_AGE_CLASSICAL  "Classical Age"
#define STICKER_AGE_MEDIEVAL   "Medieval Age"
#define STICKER_AGE_IMPERIAL   "Imperial Age"
#define STICKER_AGE_INDUSTRIAL "Industrial Age"
#define STICKER_AGE_WW1        "WW1"
#define STICKER_AGE_WW2        "WW2"
#define STICKER_AGE_COLDWAR    "Cold War"
#define STICKER_AGE_MODERN     "Modern Age"

#define STICKER_CAT_WONDERS  "Wonders"
#define STICKER_CAT_NATURAL  "Natural Wonders"
#define STICKER_CAT_TECH     "Technology"
#define STICKER_CAT_WEAPONS  "Weapons"
#define STICKER_CAT_ANIMALS  "Animals"
#define STICKER_CAT_CROPS    "Crops"
#define STICKER_CAT_MINERALS "Minerals"

/datum/sticker/spear
	id = "spear"
	index = 1
	name = "Spear"
	desc = "A sharpened stick tipped with stone - humanity's first ranged weapon."
	rarity = STICKER_COMMON
	category = STICKER_CAT_WEAPONS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_1"

/datum/sticker/flint_hatchet
	id = "flint_hatchet"
	index = 2
	name = "Flint Hatchet"
	desc = "Knapped flint lashed to a wooden handle. Sharp enough to fell a tree."
	rarity = STICKER_COMMON
	category = STICKER_CAT_WEAPONS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_1"

/datum/sticker/pottery
	id = "pottery"
	index = 6
	name = "Clay Pot"
	desc = "Fired clay shaped by hand - the first durable container."
	rarity = STICKER_COMMON
	category = STICKER_CAT_TECH
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_3"

/datum/sticker/plough
	id = "plough"
	index = 7
	name = "Wooden Plough"
	desc = "Turned the earth so civilizations could settle and feed themselves."
	rarity = STICKER_COMMON
	category = STICKER_CAT_TECH
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_3"

/datum/sticker/chicken
	id = "chicken"
	index = 24
	name = "Chicken"
	desc = "The most widespread domesticated bird - eggs, meat, and feathers."
	rarity = STICKER_COMMON
	category = STICKER_CAT_ANIMALS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_2"

/datum/sticker/cow
	id = "cow"
	index = 25
	name = "Cow"
	desc = "Milk, meat, leather, and labour - the backbone of agriculture."
	rarity = STICKER_COMMON
	category = STICKER_CAT_ANIMALS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_2"

/datum/sticker/sword
	id = "sword"
	index = 33
	name = "Iron Sword"
	desc = "A well-forged iron blade that has seen many battles."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_WEAPONS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_1"

/datum/sticker/compass
	id = "compass"
	index = 34
	name = "Navigation Compass"
	desc = "Guided explorers across uncharted oceans to new worlds."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_TECH
	age = STICKER_AGE_MEDIEVAL
	icon_state = "collectible_card_3"

/datum/sticker/cannon
	id = "cannon"
	index = 35
	name = "Iron Cannon"
	desc = "Black-powder firepower that shattered the age of castles."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_WEAPONS
	age = STICKER_AGE_MEDIEVAL
	icon_state = "collectible_card_1"

/datum/sticker/forge
	id = "forge"
	index = 38
	name = "Forge"
	desc = "The beating heart of metalworking - where ore becomes iron."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_TECH
	age = STICKER_AGE_MEDIEVAL
	icon_state = "collectible_card_3"

/datum/sticker/hanging_gardens
	id = "hanging_gardens"
	index = 48
	name = "Hanging Gardens of Babylon"
	desc = "Terraced greenery cascading down the walls of a desert city - a wonder built by love."
	rarity = STICKER_RARE
	category = STICKER_CAT_WONDERS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_5"

/datum/sticker/statue_zeus
	id = "statue_zeus"
	index = 49
	name = "Statue of Zeus"
	desc = "A towering chryselephantine figure seated upon his throne at Olympia."
	rarity = STICKER_RARE
	category = STICKER_CAT_WONDERS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_5"

/datum/sticker/alligator
	id = "alligator"
	index = 59
	name = "Alligator"
	desc = "Armoured ambush predator lurking in the waterways since the age of dinosaurs."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_ANIMALS
	age = STICKER_AGE_MODERN
	icon_state = "collectible_card_2"

/datum/sticker/sabertooth
	id = "sabertooth"
	index = 60
	name = "Sabertooth Tiger"
	desc = "Saber-long canines built for the kill - extinct but never forgotten."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_ANIMALS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_2"

/datum/sticker/mount_fuji
	id = "mount_fuji"
	index = 62
	name = "Mount Fuji"
	desc = "A perfect volcanic cone draped in snow - sacred to the gods, painted by a thousand artists."
	rarity = STICKER_RARE
	category = STICKER_CAT_NATURAL
	age = STICKER_AGE_MODERN
	icon_state = "collectible_card_2"

/datum/sticker/great_barrier_reef
	id = "great_barrier_reef"
	index = 63
	name = "Great Barrier Reef"
	desc = "The largest living structure on Earth, visible from space."
	rarity = STICKER_RARE
	category = STICKER_CAT_NATURAL
	age = STICKER_AGE_MODERN
	icon_state = "collectible_card_2"

/datum/sticker/internet
	id = "internet"
	index = 69
	name = "Internet"
	desc = "A web connecting every mind on Earth - the largest library ever built."
	rarity = STICKER_RARE
	category = STICKER_CAT_TECH
	age = STICKER_AGE_MODERN
	icon_state = "collectible_card_3"

/datum/sticker/nuclear_energy
	id = "nuclear_energy"
	index = 70
	name = "Nuclear Energy"
	desc = "Split the atom and unlocked power measured in kilotons."
	rarity = STICKER_RARE
	category = STICKER_CAT_TECH
	age = STICKER_AGE_COLDWAR
	icon_state = "collectible_card_3"

/datum/sticker/great_wall
	id = "great_wall"
	index = 71
	name = "Great Wall of China"
	desc = "Thousands of miles of stone winding over mountains - the longest structure ever built by human hands."
	rarity = STICKER_LEGENDARY
	category = STICKER_CAT_WONDERS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_5"

/datum/sticker/petra
	id = "petra"
	index = 72
	name = "Petra"
	desc = "A rose-red city half as old as time, carved into the living rock of a desert canyon."
	rarity = STICKER_LEGENDARY
	category = STICKER_CAT_WONDERS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_5"

/datum/sticker/wheat
	id = "wheat"
	index = 80
	name = "Wheat"
	desc = "The golden grain that feeds civilizations - bread of life since the Fertile Crescent."
	rarity = STICKER_COMMON
	category = STICKER_CAT_CROPS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_4"

/datum/sticker/corn
	id = "corn"
	index = 81
	name = "Corn"
	desc = "Maize - the gift of the Americas, feeding billions across the New World and the Old."
	rarity = STICKER_COMMON
	category = STICKER_CAT_CROPS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_4"

/datum/sticker/tobacco
	id = "tobacco"
	index = 87
	name = "Tobacco"
	desc = "A controversial cash crop that shaped empires, economies, and the fate of colonies."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_CROPS
	age = STICKER_AGE_IMPERIAL
	icon_state = "collectible_card_4"

/datum/sticker/opium
	id = "opium"
	index = 88
	name = "Opium"
	desc = "A potent narcotic resin that sparked wars, addiction crises, and diplomatic incidents."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_CROPS
	age = STICKER_AGE_IMPERIAL
	icon_state = "collectible_card_4"

/datum/sticker/rock
	id = "rock"
	index = 91
	name = "Rock"
	desc = "A generic rock. Boring, but essential."
	rarity = STICKER_COMMON
	category = STICKER_CAT_MINERALS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_6"

/datum/sticker/iron_ore
	id = "iron_ore"
	index = 92
	name = "Iron Ore"
	desc = "The backbone of industry - from ploughshares to swords to skyscrapers."
	rarity = STICKER_COMMON
	category = STICKER_CAT_MINERALS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_6"

/datum/sticker/silver_ore
	id = "silver_ore"
	index = 97
	name = "Silver Ore"
	desc = "A gleaming white metal - currency of kings and adornment of temples."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_MINERALS
	age = STICKER_AGE_CLASSICAL
	icon_state = "collectible_card_6"

/datum/sticker/gold_ore
	id = "gold_ore"
	index = 98
	name = "Gold Ore"
	desc = "The eternal metal - incorruptible, beautiful, and the root of countless quests."
	rarity = STICKER_UNCOMMON
	category = STICKER_CAT_MINERALS
	age = STICKER_AGE_STONE
	icon_state = "collectible_card_6"
